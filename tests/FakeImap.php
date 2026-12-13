<?php
declare(strict_types=1);

use Horde_Imap_Client as H;

/** An in-memory mailbox that answers like the real client. No network. */
final class FakeImap extends Horde_Imap_Client_Socket
{
    /** @var array<string,array{validity:int,next:int,attr:string[],msgs:array<int,array{raw:string,flags:string[],date:int}>}> */
    public array $boxes = [];
    public bool $uidplus = true;
    public int $fetches = 0;

    public function __construct()
    {
        parent::__construct(['username' => 'x', 'password' => 'x']);
    }

    public function __get($name)
    {
        return $name === 'capability' ? new Horde_Imap_Client_Data_Capability_Imap() : parent::__get($name);
    }

    public function login() {}
    public function logout() {}
    public function subscribeMailbox($mailbox, $subscribe = true) {}

    public function createMailbox($mailbox, array $opts = [])
    {
        $this->boxes[(string) $mailbox] = ['validity' => 7, 'next' => 1, 'attr' => $opts['attr'] ?? [], 'msgs' => []];
    }

    public function listMailboxes($pattern, $mode = H::MBOX_ALL, array $options = [])
    {
        return array_map(fn($b) => ['attributes' => $b['attr'], 'delimiter' => '.'], $this->boxes);
    }

    public function status($mailbox, $flags = H::STATUS_ALL, array $opts = [])
    {
        $out = [];
        foreach ((array) $mailbox as $m) {
            $b = $this->boxes[$m];
            $out[$m] = [
                'messages' => count($b['msgs']), 'uidnext' => $b['next'], 'uidvalidity' => $b['validity'],
                'unseen' => count(array_filter($b['msgs'], fn($x) => !in_array('\\seen', $x['flags'], true))),
            ];
        }
        return $out;
    }

    public function put(string $box, string $raw, array $flags = [], ?int $date = null): int
    {
        $uid = $this->boxes[$box]['next']++;
        $this->boxes[$box]['msgs'][$uid] = ['raw' => $raw, 'flags' => array_map('strtolower', $flags), 'date' => $date ?? time()];
        return $uid;
    }

    public function append($mailbox, $data, array $options = [])
    {
        return new Horde_Imap_Client_Ids(array_map(fn($d) => $this->put((string) $mailbox, $d['data'], $d['flags'] ?? []), $data));
    }

    public function search($mailbox, $query = null, array $options = [])
    {
        $q = $query ? (string) $query->build()['query']->escape() : 'ALL';
        $hit = [];
        foreach ($this->boxes[(string) $mailbox]['msgs'] as $uid => $m) {
            $ok = match (true) {
                $q === 'ALL' || $q === '' => true,
                (bool) preg_match('/^UN(\w+)$/', $q, $x) => !in_array('\\' . strtolower($x[1]), $m['flags'], true),
                (bool) preg_match('/^HEADER "?MESSAGE-ID"? "?([^"]+)"?$/i', $q, $x) => stripos($m['raw'], $x[1]) !== false,
                default => in_array('\\' . strtolower($q), $m['flags'], true),
            };
            if ($ok) {
                $hit[] = $uid;
            }
        }
        return ['count' => count($hit), 'match' => new Horde_Imap_Client_Ids($hit)];
    }

    public function fetch($mailbox, $query, array $options = [])
    {
        $this->fetches++;
        $res = new Horde_Imap_Client_Fetch_Results();
        foreach ($options['ids']->ids as $uid) {
            if (!($m = $this->boxes[(string) $mailbox]['msgs'][$uid] ?? null)) {
                continue;
            }
            $d = $res->get($uid);
            $d->setUid($uid);
            foreach ($query as $what => $arg) {
                switch ($what) {
                    case H::FETCH_STRUCTURE:
                        $d->setStructure(Horde_Mime_Part::parseMessage($m['raw'], ['no_body' => true]));
                        break;
                    case H::FETCH_ENVELOPE:
                        $h = Horde_Mime_Headers::parseHeaders($m['raw']);
                        $e = [];
                        foreach (['date', 'subject', 'from', 'reply-to', 'to', 'cc', 'bcc', 'in-reply-to', 'message-id'] as $k) {
                            if ($h[$k]) {
                                $e[$k] = in_array($k, ['from', 'reply-to', 'to', 'cc', 'bcc'], true) ? $h[$k]->getAddressList(true) : $h[$k]->value;
                            }
                        }
                        $d->setEnvelope($e);
                        break;
                    case H::FETCH_FLAGS:
                        $d->setFlags($m['flags']);
                        break;
                    case H::FETCH_SIZE:
                        $d->setSize(strlen($m['raw']));
                        break;
                    case H::FETCH_IMAPDATE:
                        $d->setImapDate('@' . $m['date']);
                        break;
                    case H::FETCH_HEADERS:
                        $h = Horde_Mime_Headers::parseHeaders($m['raw'])['references'];
                        $d->setHeaders('refs', $h ? 'References: ' . $h->value . "\r\n\r\n" : "\r\n");
                        break;
                    case H::FETCH_BODYPART:
                        foreach ($arg as $id => $o) {
                            $t = Horde_Mime_Part::getRawPartText($m['raw'], 'body', (string) $id);
                            $d->setBodyPart((string) $id, isset($o['length']) ? substr($t, $o['start'] ?? 0, $o['length']) : $t);
                        }
                        break;
                    case H::FETCH_FULLMSG:
                        $d->setFullMsg($m['raw']);
                        break;
                }
            }
        }
        return $res;
    }

    public function store($mailbox, array $options = [])
    {
        foreach ($options['ids']->ids as $uid) {
            if (isset($this->boxes[$mailbox]['msgs'][$uid])) {
                $f = &$this->boxes[$mailbox]['msgs'][$uid]['flags'];
                $f = array_values(array_unique([...array_diff($f, $options['remove'] ?? []), ...array_map('strtolower', $options['add'] ?? [])]));
                unset($f);
            }
        }
        return new Horde_Imap_Client_Ids();
    }

    public function copy($source, $dest, array $options = [])
    {
        $map = [];
        foreach ($options['ids']->ids as $uid) {
            if ($m = $this->boxes[$source]['msgs'][$uid] ?? null) {
                $map[$uid] = $this->put($dest, $m['raw'], $m['flags'], $m['date']);
                if (!empty($options['move'])) {
                    unset($this->boxes[$source]['msgs'][$uid]);
                }
            }
        }
        return $this->uidplus ? $map : true;
    }

    public function expunge($mailbox, array $options = [])
    {
        foreach ($options['ids']->ids as $uid) {
            if (in_array('\\deleted', $this->boxes[$mailbox]['msgs'][$uid]['flags'] ?? [], true)) {
                unset($this->boxes[$mailbox]['msgs'][$uid]);
            }
        }
    }
}
