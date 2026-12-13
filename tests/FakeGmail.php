<?php
declare(strict_types=1);

use Horde_Imap_Client as H;

/**
 * Gmail's version of IMAP, as Google documents it: folders are labels on one
 * copy of a message, All Mail lists every message that is not in Trash or Spam,
 * flags belong to the message, and expunging only removes a label.
 */
final class FakeGmail extends FakeImap
{
    public const ALL = '[Gmail]/All Mail';
    private const BIN = ['[Gmail]/Trash', '[Gmail]/Spam'];

    public bool $raw = true; // false: refuse X-GM-RAW

    public function __construct()
    {
        parent::__construct();
        foreach (['INBOX' => '', '[Gmail]' => '\\Noselect', self::ALL => '\\All', '[Gmail]/Drafts' => '\\Drafts', '[Gmail]/Important' => '\\Important', '[Gmail]/Sent Mail' => '\\Sent', '[Gmail]/Spam' => '\\Junk', '[Gmail]/Starred' => '\\Flagged', '[Gmail]/Trash' => '\\Trash'] as $name => $attr) {
            $this->createMailbox($name, ['attr' => $attr ? [$attr] : []]);
        }
    }

    public function __get($name)
    {
        if ($name === 'capability') {
            $c = new Horde_Imap_Client_Data_Capability_Imap();
            $c->add('X-GM-EXT-1');
            return $c;
        }
        return parent::__get($name);
    }

    public function listMailboxes($pattern, $mode = H::MBOX_ALL, array $options = [])
    {
        return array_map(fn($b) => ['delimiter' => '/'] + $b, parent::listMailboxes($pattern, $mode, $options));
    }

    /** UID of the same message in another folder, or 0. */
    private function in(string $box, string $raw): int
    {
        foreach ($this->boxes[$box]['msgs'] as $uid => $m) {
            if ($m['raw'] === $raw) {
                return $uid;
            }
        }
        return 0;
    }

    public function put(string $box, string $raw, array $flags = [], ?int $date = null): int
    {
        if (!in_array($box, self::BIN, true) && $box !== self::ALL && !$this->in(self::ALL, $raw)) {
            parent::put(self::ALL, $raw, $flags, $date);
        }
        return $this->in($box, $raw) ?: parent::put($box, $raw, $flags, $date);
    }

    public function search($mailbox, $query = null, array $options = [])
    {
        if (!str_starts_with((string) $query->build()['query']->escape(), 'X-GM-RAW')) {
            return parent::search($mailbox, $query, $options);
        }
        if ((string) $query->build()['query']->escape() !== 'X-GM-RAW "-in:inbox -in:sent -in:drafts"') {
            throw new LogicException('unexpected Gmail search');
        }
        if (!$this->raw) {
            $t = new Horde_Imap_Client_Tokenize('BAD Could not parse command');
            throw new Horde_Imap_Client_Exception_ServerResponse('IMAP error reported by server.', 0, new Horde_Imap_Client_Interaction_Server($t), new Horde_Imap_Client_Interaction_Pipeline(new Horde_Imap_Client_Fetch_Results()));
        }
        $hit = [];
        foreach ($this->boxes[(string) $mailbox]['msgs'] as $uid => $m) {
            if (!$this->in('INBOX', $m['raw']) && !$this->in('[Gmail]/Sent Mail', $m['raw']) && !$this->in('[Gmail]/Drafts', $m['raw'])) {
                $hit[] = $uid;
            }
        }
        return ['count' => count($hit), 'match' => new Horde_Imap_Client_Ids($hit)];
    }

    public function store($mailbox, array $options = [])
    {
        foreach ($options['ids']->ids as $uid) {
            $raw = $this->boxes[$mailbox]['msgs'][$uid]['raw'] ?? null;
            foreach (array_keys($raw === null ? [] : $this->boxes) as $box) {
                if (($twin = $this->in($box, $raw)) && ($box === $mailbox || ($options['add'] ?? []) !== ['\\deleted'])) {
                    parent::store($box, ['ids' => new Horde_Imap_Client_Ids([$twin])] + $options);
                }
            }
        }
        return new Horde_Imap_Client_Ids();
    }

    public function copy($source, $dest, array $options = [])
    {
        $map = [];
        foreach ($options['ids']->ids as $uid) {
            if (!($m = $this->boxes[$source]['msgs'][$uid] ?? null)) {
                continue;
            }
            if (!empty($options['move'])) {
                if ($source === self::ALL) {
                    throw new LogicException('All Mail cannot be moved out of');
                }
                unset($this->boxes[$source]['msgs'][$uid]);
            }
            if (in_array($dest, self::BIN, true)) {
                foreach (array_keys($this->boxes) as $box) {
                    unset($this->boxes[$box]['msgs'][$this->in($box, $m['raw'])]);
                }
            }
            $map[$uid] = $this->put((string) $dest, $m['raw'], $m['flags'], $m['date']);
        }
        return $this->uidplus ? $map : true;
    }

    /** Folders a message is listed in, for the tests to compare. */
    public function labels(string $needle): array
    {
        $out = [];
        foreach ($this->boxes as $name => $b) {
            foreach ($b['msgs'] as $m) {
                if (str_contains($m['raw'], $needle)) {
                    $out[] = $name;
                }
            }
        }
        sort($out);
        return $out;
    }
}
