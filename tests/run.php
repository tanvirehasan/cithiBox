<?php
// php tests/run.php   - works in its own temporary folder, which is removed afterwards.
declare(strict_types=1);

namespace CithiBox;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$tmp = sys_get_temp_dir() . '/cithibox_test_' . getmypid();
mkdir($tmp);
$cfg = require dirname(__DIR__) . (is_file(dirname(__DIR__) . '/config.php') ? '/config.php' : '/config.sample.php');
file_put_contents("$tmp/config.php", '<?php return ' . var_export($cfg, true) . ';');
define('CB_STORAGE', $tmp);
define('CB_CONFIG', "$tmp/config.php");
require_once dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/FakeImap.php';
require __DIR__ . '/FakeGmail.php';
require __DIR__ . '/fixtures.php';
// The sign-in tests need a session, and PHP refuses to renew one once output has started,
// so the report is held back and printed at the end.
ob_start();
session_save_path("$tmp/sessions");
session_start();

register_shutdown_function(function () use ($tmp) {
    session_write_close(); // its file would stay locked and could not be removed
    if ((error_get_last()['type'] ?? 0) & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) {
        echo "\nstopped early:\n" . @file_get_contents("$tmp/logs/app.log");
    }
    Db::close();
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($tmp);
});

$fails = 0;
function check(string $what, mixed $got, mixed $want = true): void
{
    global $fails;
    if ($got === $want) {
        echo "  ok  $what\n";
        return;
    }
    $fails++;
    echo "FAIL  $what\n      got  " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n      want " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
}
function account(string $email): array
{
    return Accounts::get(Db::insert('accounts', ['email' => $email, 'name' => 'Tanvir', 'username' => $email, 'password_enc' => Crypto::encrypt('s3cret'), 'imap_host' => 'h', 'smtp_host' => 'h', 'created_at' => time()]));
}
function fully(int $id): array
{
    do {
        $r = Sync::account(Accounts::get($id), 60.0, true);
    } while (!$r['done']);
    return $r;
}
function find(array $list, string $subject): ?array
{
    foreach ($list['rows'] as $r) {
        if (str_contains($r['subject'], $subject)) {
            return $r;
        }
    }
    return null;
}

$box = \cb_mailbox(true);
$box2 = \cb_mailbox_info(true);
Imap::$connector = fn($user) => $user === 'tanvir@cithi.test' ? $box : $box2;
$a = account('tanvir@cithi.test');
$b = account('info@cithi.test');
$A = (int) $a['id'];

echo "import\n";
check('password is not stored in the clear', str_contains($a['password_enc'], 's3cret'), false);
check('password decrypts', Crypto::decrypt($a['password_enc']), 's3cret');
fully($A);
fully((int) $b['id']);
$server = array_sum(array_map(fn($x) => count($x['msgs']), $box->boxes));
check('every message imported', (int) Db::val('SELECT COUNT(*) FROM messages WHERE account_id=?', [$A]), $server);
check('roles found', Db::col('SELECT role FROM folders WHERE account_id=? AND role IS NOT NULL ORDER BY role', [$A]), ['drafts', 'inbox', 'junk', 'sent', 'trash']);
check('declared Junk wins over folder called spam', Db::val("SELECT path FROM folders WHERE account_id=? AND role='junk'", [$A]), 'INBOX.Junk');
check('folder label drops INBOX prefix', Db::val("SELECT name FROM folders WHERE path='INBOX.Clients.Dhaka'"), 'Clients/Dhaka');
$before = $box->fetches;
$r = Sync::account(Accounts::get($A));
check('second pass finds nothing new', [$r['changed'], $r['done'], $box->fetches - $before], [false, true, 0]);

echo "lists\n";
$in = Messages::list(['view' => 'inbox']);
check('unified inbox size', $in['total'], 140); // 8 conversations + 130 singles + 2 in the other account
check('page size', count($in['rows']), 50);
$q = $in['rows'][0];
check('newest conversation first', $q['subject'], 'কোটেশন দরকার: ৫০টি অফিস চেয়ার');
check('conversation spans Inbox and Sent', $q['count'], 3);
check('row acts only on its own folder', count($q['ids']), 2);
check('senders', array_map(fn($p) => $p['me'] ? 'me' : $p['n'], $q['people']), ['রাফি আহমেদ', 'me']);
check('attachment flag', $q['attach']);
check('unread', $q['seen'], false);
check('snippet has no quoted text', $q['snippet'], 'দাম ঠিক আছে। PO সংযুক্ত করলাম, আগামী রবিবার থেকে কাজ শুরু করতে পারেন। রাফি');
check('reply before its parent is threaded', find($in, 'Contract draft')['count'], 2);
check('legacy charset subject and text', [find($in, 'Reuni')['subject'] ?? null, find($in, 'Reuni')['snippet'] ?? null], ['Reunión mañana', 'Hola, ¿qué tal? Nos vemos mañana.']);
check('inline picture is not an attachment', find($in, 'hosting plan')['attach'], false);
check('html-only snippet', str_starts_with(find($in, 'hosting plan')['snippet'], 'Your plan renews soon Business Hosting renews on 28 December 2026.'));
check('message without subject or id', find(Messages::list(['view' => 'search', 'q' => 'from:scanner']), '')['subject'], '');
check('one account', Messages::list(['view' => 'inbox', 'account' => $b['id']])['total'], 2);
check('last page is clamped', Messages::list(['view' => 'inbox', 'page' => 99])['page'], 3);
check('sent shows recipients', find(Messages::list(['view' => 'sent']), 'Proposal')['people'][0]['n'], 'Shahana Begum');
$st = Messages::state();
check('state has no password', array_key_exists('password_enc', $st[0]), false);

echo "search\n";
$s = fn($q) => Messages::list(['view' => 'search', 'q' => $q])['total'];
check('Bangla body text', $s('মিরপুর'), 1);
check('vowel signs matter', $s('মিরপার'), 0);
check('from', $s('from:kamrul'), 1);
check('from + text', $s('from:rafi চেয়ার'), 1);
check('phrase', $s('"shorten the notice"'), 1);
check('has:attachment', $s('has:attachment'), 1);
check('is:starred', $s('is:starred'), 1);
check('junk is left out', $s('lottery'), 0);
check('in:spam', $s('in:spam lottery'), 1);
check('% is literal', $s('%'), 0);

echo "bodies\n";
$th = Messages::thread($q['thread'], $q['last']);
check('thread order', array_map(fn($m) => $m['role'], $th['messages']), ['inbox', 'sent', 'inbox']);
$last = $th['messages'][2]['id'];
$body = Messages::bodies([$last])[$last];
check('html chosen over plain', [$body['is_plain'], str_contains($body['html'], '<b>PO</b>')], [false, true]);
check('attachment names', array_column($body['files'], 'name'), ['PO-2026-118.pdf', 'অফিস লেআউট.png']);
$f = Messages::withImap($last, fn($i, $p, $u) => Body::file($i, $p, $u, $body['files'][1]['part']));
check('attachment survives intact', $f['data'] === \cb_png());
$sent = Messages::bodies([$th['messages'][1]['id']])[$th['messages'][1]['id']];
check('quoted tail is marked', (bool) preg_match('~class="cb-quote">.*মিরপুর~s', $sent['html']));
$hid = find($in, 'hosting plan')['last'];
$hb = Messages::bodies([$hid])[$hid];
check('cid becomes a local url', str_contains($hb['html'], "api.php?a=att&id=$hid&part="));
check('inline picture marked', $hb['files'][0]['inline']);
$fl = find($in, 'Minutes')['last'];
check('flowed text is unwrapped', str_contains(Messages::bodies([$fl])[$fl]['plain'], 'sending program and should'));
$nl = find(Messages::list(['view' => 'search', 'q' => 'from:nusrat']), '')['last'];
check('link stops before the full stop', str_contains(Messages::bodies([$nl])[$nl]['html'], '<a href="https://shishubikash.test/contact">https://shishubikash.test/contact</a>.'));

echo "actions\n";
$row = find($in, '14 new orders');
$res = Messages::act('archive', $row['ids']);
check('archive folder is created below INBOX', isset($box->boxes['INBOX.Archive']) && count($box->boxes['INBOX.Archive']['msgs']) === 1);
check('gone from inbox', find(Messages::list(['view' => 'inbox']), '14 new orders'), null);
check('in archive', Messages::list(['view' => 'archive'])['total'], 1);
Messages::act('restore', [], $res);
check('undo brings it back', find(Messages::list(['view' => 'inbox']), '14 new orders')['ids'], $row['ids']);
$box->uidplus = false;
$res = Messages::act('trash', $row['ids']);
check('move works without UIDPLUS', [count($res['undo']), Messages::list(['view' => 'trash'])['total']], [1, 1]);
$box->uidplus = true;
fully($A);
check('sync after a move makes no duplicate', (int) Db::val("SELECT COUNT(*) FROM messages WHERE subject='14 new orders are waiting to ship'"), 1);
Messages::act('delete', $row['ids']);
check('delete forever', count($box->boxes['INBOX.Trash']['msgs']), 0);
Messages::act('read', $q['ids']);
check('read flag reaches the server', array_filter($box->boxes['INBOX']['msgs'], fn($m) => str_contains($m['raw'], '<q3@padma.test>') && in_array('\\seen', $m['flags'], true)) !== []);
Messages::emptyRole('junk', 0);
check('empty spam', [count($box->boxes['INBOX.Junk']['msgs']), Messages::list(['view' => 'junk'])['total']], [0, 0]);

echo "changes made elsewhere\n";
$uid = array_key_last($box->boxes['INBOX']['msgs']);
$box->boxes['INBOX']['msgs'][$uid]['flags'] = ['\\flagged'];
unset($box->boxes['INBOX']['msgs'][$uid - 1]);
\cb_put($box, 'INBOX', 5, ['From' => \cb_addr('New Person', 'new@person.test'), 'To' => 'tanvir@cithi.test', 'Subject' => 'Just arrived'], 'hello');
$r = Sync::account(Accounts::get($A));
check('new mail is announced once', array_column($r['new'], 'subject'), ['Just arrived']);
$fid = Db::val("SELECT id FROM folders WHERE account_id=? AND role='inbox'", [$A]);
check('flag change picked up', Db::one('SELECT seen,flagged FROM messages WHERE folder_id=? AND uid=?', [$fid, $uid]), ['seen' => 0, 'flagged' => 1]);
check('deletion picked up', Db::val('SELECT COUNT(*) FROM messages WHERE folder_id=? AND uid=?', [$fid, $uid - 1]), 0);
$box->boxes['INBOX']['validity'] = 8;
fully($A);
check('renumbered folder is re-imported', (int) Db::val('SELECT COUNT(*) FROM messages WHERE folder_id=?', [$fid]), count($box->boxes['INBOX']['msgs']));

echo "writing\n";
$last = (int) Db::val("SELECT id FROM messages WHERE message_id='q3@padma.test'");
$p = Mailer::prepare('replyall', $last);
check('reply to sender', array_column($p['to'], 'e'), ['rafi@padmatraders.test']);
check('reply-all keeps others, drops me', array_column($p['cc'], 'e'), ['accounts@padmatraders.test']);
check('Re: is not doubled', $p['subject'], 'Re: কোটেশন দরকার: ৫০টি অফিস চেয়ার');
$mr = (int) Db::val("SELECT id FROM messages WHERE subject='Minutes from Thursday'");
check('Reply-To is honoured', array_column(Mailer::prepare('reply', $mr)['to'], 'e'), ['team@rana.test']);
$fw = Mailer::prepare('forward', $last);
check('forward carries attachments', array_column($fw['files'], 'name'), ['PO-2026-118.pdf', 'অফিস লেআউট.png']);
$hid = (int) Db::val("SELECT id FROM messages WHERE subject LIKE 'Your hosting plan%'");
$hr = Mailer::prepare('reply', $hid);
check('quoted picture is copied, not listed', [(bool) preg_match('/api\.php\?a=upl&t=[0-9a-f]{32}/', $hr['html']), $hr['files']], [true, []]);

$d1 = Mailer::saveDraft(['account' => $A, 'to' => [], 'subject' => 'খসড়া', 'html' => 'প্রথম <img src="' . htmlspecialchars(preg_replace('~.*(api\.php\?a=upl&t=[0-9a-f]{32}).*~s', '$1', $hr['html'])) . '">', 'files' => [$fw['files'][0]['token']]])['draft'];
$drafts = fn() => array_values($box->boxes['INBOX.Drafts']['msgs']);
check('draft without recipient is saved', [count($drafts()), $d1 > 0, str_contains($drafts()[0]['raw'], 'cithibox.invalid')], [1, true, false]);
$d2 = Mailer::saveDraft(['account' => $A, 'to' => [['n' => 'রাফি', 'e' => 'rafi@padmatraders.test']], 'bcc' => [['n' => '', 'e' => 'hidden@x.test']], 'subject' => 'খসড়া', 'html' => 'দ্বিতীয় <img src="cid:none">', 'files' => [$fw['files'][0]['token']], 'draft' => $d1, 'ref' => $last])['draft'];
check('saving again replaces it', count($drafts()), 1);
$o = Mailer::prepare('draft', $d2);
check('draft reopens complete', [$o['subject'], $o['to'], array_column($o['bcc'], 'e'), array_column($o['files'], 'name'), $o['ref']], ['খসড়া', [['n' => 'রাফি', 'e' => 'rafi@padmatraders.test']], ['hidden@x.test'], ['PO-2026-118.pdf'], $last]);
check('drafts list', Messages::list(['view' => 'drafts'])['rows'][0]['draft']);
check('draft joins the conversation', count(Messages::thread((int) Db::val('SELECT thread_id FROM messages WHERE id=?', [$last]), $last)['messages']), 4);
Mailer::discard($d2);
check('discard', count($drafts()), 0);
try {
    Mailer::send(['account' => $A, 'to' => [['e' => 'not-an-address']], 'subject' => 'x']);
    check('bad address is refused', false);
} catch (AppError $e) {
    check('bad address is refused', [$e->key, $e->detail], ['address_invalid', 'not-an-address']);
}
try {
    Mailer::send(['account' => $A, 'to' => [], 'subject' => 'x']);
    check('nobody to send to', false);
} catch (AppError $e) {
    check('nobody to send to', $e->key, 'no_recipients');
}

$out = [];
Mailer::$deliver = function ($m) use (&$out) { $out[] = $m; };
$nSent = count($box->boxes['INBOX.Sent']['msgs']);
$d = Mailer::saveDraft(['account' => $A, 'to' => [['n' => '', 'e' => 'rafi@padmatraders.test']], 'subject' => 'Re: x', 'html' => 'y', 'ref' => $last])['draft'];
$r = Mailer::send(['account' => $A, 'to' => [['n' => 'রাফি', 'e' => 'rafi@padmatraders.test']], 'bcc' => [['n' => '', 'e' => 'boss@x.test']], 'subject' => 'Re: কোটেশন', 'html' => '<b>ধন্যবাদ</b> <img src="data:image/png;base64,' . base64_encode(\cb_png()) . '">', 'files' => [$fw['files'][0]['token']], 'ref' => $last, 'draft' => $d]);
$mime = $out[0]->getSentMIMEMessage();
check('sent', $r, ['sent' => true, 'warning' => null]);
check('recipient copy hides Bcc', str_contains($mime, 'boss@x.test'), false);
check('threading headers', [(bool) preg_match('/^In-Reply-To: <q3@padma\.test>/mi', $mime), (bool) preg_match('/^References: <q1@padma\.test>\s+<q2@cithi\.test>\s+<q3@padma\.test>/mi', $mime)], [true, true]);
check('pasted picture is embedded', [(bool) preg_match('/^Content-ID: <[0-9a-f]+@cithibox>/mi', $mime), str_contains($mime, 'data:image')], [true, false]);
$copy = end($box->boxes['INBOX.Sent']['msgs']);
check('own copy is in Sent, read, with Bcc', [count($box->boxes['INBOX.Sent']['msgs']) - $nSent, $copy['flags'], str_contains($copy['raw'], 'boss@x.test')], [1, ['\\seen'], true]);
check('draft is gone after sending', count($drafts()), 0);
check('original is marked answered', (int) Db::val('SELECT answered FROM messages WHERE id=?', [$last]), 1);
check('sent reply joins the conversation', Db::val("SELECT m.thread_id=(SELECT thread_id FROM messages WHERE id=?) FROM messages m WHERE m.subject='Re: কোটেশন'", [$last]), 1);

echo "contacts\n";
check('suggest by Bangla name', array_column(Contacts::suggest('রাফি'), 'e'), ['rafi@padmatraders.test']);
check('own address is not suggested', Contacts::suggest('tanvir@cithi'), []);

echo "gmail\n";
check('gmail address', Accounts::detect('demo@gmail.com')['imap_host'], Imap::GMAIL);
check('own domain at Google', Accounts::detect('someone@company.test', true)['smtp_host'], 'smtp.gmail.com');
$gm = \cb_mailbox_gmail();
Imap::$connector = fn($user) => $gm;
$g = Accounts::save(['email' => 'Demo@gmail.com', 'password' => 'abcd efgh ijkl mnop'] + Accounts::detect('demo@gmail.com'));
$G = (int) $g['id'];
check('App Password is stored without its spaces', Crypto::decrypt(Accounts::get($G)['password_enc']), 'abcdefghijklmnop');
fully($G);
$v = fn(string $view, array $more = []) => array_column(Messages::list(['view' => $view, 'account' => $G] + $more)['rows'], 'subject');
$ids = fn(string $view, string $subject, array $more = []) => find(Messages::list(['view' => $view, 'account' => $G] + $more), $subject)['ids'] ?? [];
$folder = fn(string $path) => (int) Db::val('SELECT id FROM folders WHERE account_id=? AND path=?', [$G, $path]);
check('roles', Db::col('SELECT role FROM folders WHERE account_id=? AND selectable=1 AND role IS NOT NULL ORDER BY role', [$G]), ['archive', 'drafts', 'inbox', 'junk', 'sent', 'trash']);
check('a label called Trash is only a label', Db::val("SELECT role FROM folders WHERE id=?", [$folder('Work/Trash')]), null);
check('archive holds what left the inbox', $v('archive'), ['Your ticket to Sylhet', 'Signed agreement']);
check('archived mail can be found', $v('search', ['q' => 'sylhet']), ['Your ticket to Sylhet']);
check('labelled mail is listed once', $v('search', ['q' => 'budget']), ['Budget for next year']);
check('labelled mail counts as one message', find(Messages::list(['view' => 'search', 'account' => $G, 'q' => 'budget']), 'Budget')['count'], 1);

Messages::act('read', $ids('inbox', 'Budget'));
check('read under one label is read under all', (int) Db::val("SELECT COUNT(*) FROM messages WHERE account_id=? AND subject LIKE 'Budget%' AND seen=0", [$G]), 0);

$res = Messages::act('archive', $ids('search', 'Budget', ['q' => 'budget']));
check('archiving keeps the label', $gm->labels('Budget'), ['Work', \FakeGmail::ALL]);
check('archived at once', [$v('inbox'), in_array('Budget for next year', $v('archive'), true)], [['A new sign-in to your account'], true]);
fully($G);
check('still so after a sync', [count($v('inbox')), count($v('archive')), $v('folder', ['folder' => $folder('Work')])], [1, 3, ['Budget for next year', 'Signed agreement']]);
Messages::act('restore', [], $res);
fully($G);
check('undo puts it back in the inbox', [$gm->labels('Budget'), count($v('archive'))], [['INBOX', 'Work', \FakeGmail::ALL], 2]);

Messages::act('inbox', $ids('folder', 'Signed', ['folder' => $folder('Work')]));
Sync::account(Accounts::get($G));
check('back to the inbox keeps the label', [$gm->labels('Signed'), in_array('Signed agreement', $v('folder', ['folder' => $folder('Work')]), true)], [['INBOX', 'Work', \FakeGmail::ALL], true]);
Messages::act('move', $ids('archive', 'Sylhet'), ['folder' => $folder('Work')]);
Sync::account(Accounts::get($G));
check('filing archived mail adds a label', [$gm->labels('Sylhet'), in_array('Your ticket to Sylhet', $v('archive'), true)], [['Work', \FakeGmail::ALL], true]);

$res = Messages::act('trash', $ids('inbox', 'Budget'));
check('deleting takes it out of every label', [$gm->labels('Budget'), $v('search', ['q' => 'budget']), $v('trash')], [['[Gmail]/Trash'], [], ['Budget for next year']]);
Messages::act('restore', [], $res);
check('undo brings it back from the trash', [$gm->labels('Budget'), count($ids('inbox', 'Budget'))], [['INBOX', \FakeGmail::ALL], 1]);
$gm->uidplus = false;
Messages::act('trash', $ids('search', 'Signed', ['q' => 'signed']));
$gm->uidplus = true;
check('deleting from a search, three copies, no UIDPLUS', [$gm->labels('Signed'), $v('trash')], [['[Gmail]/Trash'], ['Signed agreement']]);
Messages::act('delete', $ids('trash', 'Signed'));
check('delete forever', $gm->labels('Signed'), []);
Messages::act('inbox', $ids('junk', 'Claim'));
check('not spam leaves the spam folder', $gm->labels('Claim'), ['INBOX', \FakeGmail::ALL]);

$d = Mailer::saveDraft(['account' => $G, 'to' => [], 'subject' => 'Plan A', 'html' => 'x'])['draft'];
$d = Mailer::saveDraft(['account' => $G, 'to' => [], 'subject' => 'Plan B', 'html' => 'x', 'draft' => $d])['draft'];
check('old draft copies leave nothing behind', [$gm->labels('Plan A'), $gm->labels('Plan B')], [[], [\FakeGmail::ALL, '[Gmail]/Drafts']]);
Mailer::$deliver = function ($m) use ($gm) { $gm->put('[Gmail]/Sent Mail', $m->getSentMIMEMessage(), ['\\Seen']); }; // as Gmail does
$r = Mailer::send(['account' => $G, 'to' => [['n' => '', 'e' => 'sadia@karim.test']], 'subject' => 'Plan B', 'html' => 'x', 'draft' => $d]);
check('sent mail is listed once, straight away', [$r['warning'], $gm->labels('Plan B'), count(array_keys($v('sent'), 'Plan B', true))], [null, [\FakeGmail::ALL, '[Gmail]/Sent Mail'], 1]);

$gm->raw = false;
Db::exec("UPDATE folders SET sig='stale' WHERE account_id=?", [$G]);
\cb_put($gm, 'INBOX', 5, ['From' => 'a@x.test', 'To' => 'demo@gmail.com', 'Subject' => 'After a refusal'], 'hi');
$n = count($v('archive'));
$r = fully($G);
check('if Google refuses the archive search, the rest still works', [$r['done'], in_array('After a refusal', $v('inbox'), true), count($v('archive'))], [true, true, $n]);
$gm->raw = true;
file_put_contents("$tmp/logs/app.log", '');
unset($gm->boxes['[Gmail]/Trash']);
fully($G);
try {
    Messages::act('trash', $ids('inbox', 'A new sign-in'));
    check('hidden Trash is reported', false);
} catch (AppError $e) {
    check('hidden Trash is reported', [$e->key, $e->detail, isset($gm->boxes['Trash'])], ['gmail_folder_hidden', 'Trash', false]);
}
Imap::$connector = fn($user) => $box;

echo "outlook\n";
$fails_with = function (callable $fn): ?string {
    try {
        $fn();
    } catch (AppError $e) {
        return $e->key;
    }
    return null;
};
$asked = [];
Microsoft::$http = function ($url, $form) use (&$asked) {
    $asked[] = [$url, $form];
    return \cb_microsoft($url, $form);
};
$ol = \cb_mailbox_outlook();
Imap::$connector = fn($user) => $ol;
check('outlook address', Accounts::detect('demo@outlook.com'), ['microsoft' => true, 'imap_host' => 'outlook.office365.com', 'imap_port' => 993, 'imap_secure' => 'ssl', 'smtp_host' => 'smtp-mail.outlook.com', 'smtp_port' => 587, 'smtp_secure' => 'tls']);
check('who hosts a domain', [Microsoft::hosts('hotmail.co.uk', [['target' => 'hotmail-co-uk.olc.protection.outlook.com']]), Microsoft::hosts('firm.test', [['target' => 'firm-test.mail.protection.outlook.com']]), Microsoft::hosts('firm.test', [['target' => 'mail.firm.test']]), Microsoft::hosts('firm.test', [])], ['personal', 'work', null, null]);
check('not registered yet', $fails_with(fn() => Microsoft::start('demo@outlook.com')), 'ms_app_id');
$home = 'http://localhost/cithiBox/oauth.html';
check('a wrong application id', $fails_with(fn() => Microsoft::configure('cithiBox', $home)), 'ms_app_id');
check('addresses Microsoft would refuse', array_map(fn($u) => $fails_with(fn() => Microsoft::configure('1a2b3c4d-1234-1234-1234-123456789abc', $u)), ['http://192.168.0.5/oauth.html', 'http://localhost.evil.test/oauth.html', 'https://mail.example.com/oauth.html?x=1', 'https://mail.example.com/oauth.html', $home]), ['ms_redirect', 'ms_redirect', 'ms_redirect', null, null]);

$go = function (string $code, ?int $id = null, array $more = []) {
    $s = Microsoft::start('demo@outlook.com');
    parse_str(parse_url($s['url'], PHP_URL_QUERY), $q);
    return [$q, Microsoft::finish($more + ['code' => $code, 'state' => $s['state']], $id)];
};
[$q, $o] = $go('demo@outlook.com');
$O = (int) $o['id'];
$sent = end($asked)[1];
check('PKCE: the code only works with our verifier', [$q['code_challenge_method'], $q['code_challenge']], ['S256', rtrim(strtr(base64_encode(hash('sha256', $sent['code_verifier'], true)), '+/', '-_'), '=')]);
check('asks for mail and nothing else of the mailbox', $q['scope'], 'openid email profile offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send');
check('personal accounts use their own sign-in', parse_url(end($asked)[0], PHP_URL_PATH), '/consumers/oauth2/v2.0/token');
check('account is set up from the sign-in', [$o['email'], $o['auth'], $o['name'], $o['smtp_host']], ['demo@outlook.com', 'microsoft', 'Tanvir', 'smtp-mail.outlook.com']);
check('the browser never sees a token', preg_match('/refresh|first/', json_encode([$o, Messages::state()])), 0);
check('tokens are not stored in the clear', str_contains(Accounts::get($O)['password_enc'], 'refresh'), false);
check('an old answer is refused', $fails_with(fn() => Microsoft::finish(['code' => 'demo@outlook.com', 'state' => $q['state']], null)), 'ms_expired');
check('an answer to someone else is refused', $fails_with(function () { Microsoft::start('demo@outlook.com'); Microsoft::finish(['code' => 'demo@outlook.com', 'state' => 'guess'], null); }), 'ms_expired');
check('registered as the wrong kind of app', $fails_with(fn() => $go('web')), 'ms_app_type');
check('signing in as someone else is noticed', $fails_with(fn() => $go('other@outlook.com', $O)), 'ms_wrong_account');
check('adding it again renews it', (int) $go('demo@outlook.com')[1]['id'], $O);
[, $w] = $go('me@firm.test');
check('work account', [$w['smtp_host'], (int) $w['id'] !== $O], ['smtp.office365.com', true]);
Accounts::delete((int) $w['id']);

fully($O);
check('only mail folders are read', Db::col('SELECT path FROM folders WHERE account_id=? AND selectable=1 ORDER BY path', [$O]), ['Archive', 'Deleted', 'Drafts', 'INBOX', 'Junk', 'Receipts', 'Sent']);
check('its mail', array_column(Messages::list(['view' => 'all', 'account' => $O])['rows'], 'subject'), ['Photos from the trip', 'Your receipt']);

$set = fn(array $x) => Db::update('accounts', $O, ['password_enc' => Crypto::encrypt(json_encode($x + json_decode(Crypto::decrypt(Accounts::get($O)['password_enc']), true)))]);
$n = count($asked);
check('a good token is reused', [Microsoft::token(Accounts::get($O)), count($asked) - $n], ['first', 0]);
$set(['exp' => time() + 60]);
check('one about to expire is renewed', [Microsoft::token(Accounts::get($O)), json_decode(Crypto::decrypt(Accounts::get($O)['password_enc']), true)['refresh'], Microsoft::token(Accounts::get($O)), count($asked) - $n], ['renewed', 'refresh-2', 'renewed', 1]);
$smtp = Accounts::smtp(Accounts::get($O));
check('sending signs in with the token', [$smtp->AuthType, $smtp->Password, base64_decode($smtp->getOAuth()->getOauth64())], ['XOAUTH2', '', "user=demo@outlook.com\1auth=Bearer renewed\1\1"]);
$e = Accounts::save(['name' => 'New Name', 'imap_host' => 'elsewhere.test', 'password' => 'x', 'signature' => 'Bye'], $O);
check('editing keeps the sign-in', [$e['name'], $e['signature'], $e['imap_host'], Microsoft::token(Accounts::get($O))], ['New Name', 'Bye', 'outlook.office365.com', 'renewed']);

Mailer::$deliver = function ($m) use ($ol) { $ol->put('Sent', $m->getSentMIMEMessage(), ['\\Seen']); }; // as Outlook.com does
Mailer::send(['account' => $O, 'to' => [['n' => '', 'e' => 'sadia@karim.test']], 'subject' => 'Thanks', 'html' => 'x']);
check('sent mail is listed once', array_column(Messages::list(['view' => 'sent', 'account' => $O])['rows'], 'subject'), ['Thanks']);

$set(['exp' => 0, 'refresh' => 'revoked']);
check('a withdrawn sign-in is reported', [$fails_with(fn() => Sync::account(Accounts::get($O))), Accounts::get($O)['sync_error']], ['ms_signin', 'ms_signin']);
$go('demo@outlook.com', $O);
check('signing in again repairs it', [Accounts::get($O)['sync_error'], $fails_with(fn() => Sync::account(Accounts::get($O)))], ['', null]);
file_put_contents("$tmp/logs/app.log", '');
Imap::$connector = fn($user) => $box;

echo "signing in\n";
session_status() === PHP_SESSION_ACTIVE || session_start(); // the Microsoft sign-in above closes it, as it does on the server
$from = function (string $ip, array $headers = []) {
    foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $k) {
        unset($_SERVER[$k]);
    }
    $_SERVER = ['REMOTE_ADDR' => $ip] + $headers + $_SERVER;
};
$from('203.0.113.9');
check('no password and no setup key: nothing to choose', [Auth::isSetUp(), Auth::setupState(), $fails_with(fn() => Auth::setUp('a long password', ''))], [false, 'none', 'setup_closed']);
Auth::$key = 'too short';
check('a short setup key is pointed out', [Auth::setupState(), $fails_with(fn() => Auth::setUp('a long password', 'too short'))], ['short', 'setup_closed']);
Auth::$key = '  my own setup phrase ';
check('with a setup key the browser may choose', Auth::setupState(), 'key');
check('a wrong setup key is refused', $fails_with(fn() => Auth::setUp('a long password', 'my own setup phrasE')), 'setup_key');
check('a short password does not use up the key', [$fails_with(fn() => Auth::setUp('short', 'my own setup phrase')), Auth::setupState()], ['password_short', 'key']);
Auth::$key = null;
check('no password until one is set', [Auth::isSetUp(), $fails_with(fn() => Auth::login('a long password'))], [false, 'login_bad']);
$cli = function (string $typed) use ($tmp): array {
    $p = proc_open([PHP_BINARY, '-r', 'define("CB_STORAGE", $argv[1]); define("CB_CONFIG", $argv[1] . "/config.php"); require $argv[2];', $tmp, dirname(__DIR__) . '/bin/password.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $typed);
    fclose($pipes[0]);
    $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($p), $o];
};
[$rc, $o] = $cli("a long password\nsomething else\n");
check('the terminal refuses two different passwords', [$rc, str_contains($o, 'do not match'), Auth::isSetUp()], [1, true, false]);
[$rc, $o] = $cli("short\nshort\n");
check('and short ones', [$rc, str_contains($o, 'at least 8'), Auth::isSetUp()], [1, true, false]);
[$rc, $o] = $cli("a long password\na long password\n");
check('the terminal sets the password', [$rc, str_contains($o, 'Password set'), Auth::isSetUp()], [0, true, true], );
check('and it works in the browser', $fails_with(fn() => Auth::login('a long password')), null);
check('no setup key, no setup in the browser', [Auth::setupState(), $fails_with(fn() => Auth::setUp('another password', ''))], [null, 'setup_closed']);
Auth::$key = 'a new phrase for a reset';
check('a new setup key opens a reset', Auth::setupState(), 'reset');
check('the reset needs that key', $fails_with(fn() => Auth::setUp('another password', 'a long password')), 'setup_key');
check('with it, the password is replaced', [$fails_with(fn() => Auth::setUp('another password', 'a new phrase for a reset')), $fails_with(fn() => Auth::login('a long password')), $fails_with(fn() => Auth::login('another password'))], [null, 'login_bad', null]);
check('and the key works only once', [Auth::setupState(), $fails_with(fn() => Auth::setUp('a third password', 'a new phrase for a reset'))], [null, 'setup_closed']);
Auth::$key = 'the next phrase in config';
$cfgFile = "$tmp/config.php";
$plain = file_get_contents($cfgFile);
file_put_contents($cfgFile, '<?php return ' . var_export(['setup_key' => 'the next phrase in config'] + $cfg, true) . ';');
[$rc] = $cli("a long password\na long password\n");
file_put_contents($cfgFile, $plain);
check('setting it in the terminal retires the key in config.php too', [$rc, Auth::setupState(), $fails_with(fn() => Auth::login('a long password'))], [0, null, null]);
Auth::$key = null;
$tries = fn(string $pw, int $n) => array_values(array_unique(array_map(fn() => $fails_with(fn() => Auth::login($pw)), range(1, $n))));
check('wrong passwords are refused one by one', $tries('wrong', 8), ['login_bad']);
check('then that address is locked, even with the right password', [$fails_with(fn() => Auth::login('wrong')), $fails_with(fn() => Auth::login('a long password'))], ['login_locked', 'login_locked']);
$from('198.51.100.7');
check('but nobody else is', $fails_with(fn() => Auth::login('a long password')), null);
$from('2001:db8:1:2::5');
$tries('wrong', 8);
$from('2001:db8:1:2::99');
check('one IPv6 network counts as one address', $fails_with(fn() => Auth::login('a long password')), 'login_locked');
$from('2001:db8:1:3::5');
check('the next network is separate', $fails_with(fn() => Auth::login('a long password')), null);
$from('198.51.100.7');
$tries('wrong', 3);
Auth::login('a long password');
check('signing in clears the count', $tries('wrong', 8), ['login_bad']);
$tries('wrong', 9);
[$rc] = $cli("a long password\na long password\n");
check('a new password from the terminal lifts the lock', [$rc, $fails_with(fn() => Auth::login('a long password'))], [0, null]);
check('stack traces do not quote passwords', ini_get('zend.exception_ignore_args'), '1');

echo "passkeys\n";
$u = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$ec = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 2048, 'curve_name' => 'prime256v1'];
$cnf = "$tmp/openssl.cnf"; // PHP on Windows makes no keys without one
file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n");
$pair = function (array $o) use ($cnf) {
    $k = openssl_pkey_new($o + ['config' => $cnf]);
    return [$k, base64_decode(preg_replace('~-----[^-]+-----|\s~', '', openssl_pkey_get_details($k)['key']))];
};
/** What a browser sends. $o bends one part of it. */
$answer = function (string $type, string $challenge, array $key, string $id, array $o = []) use ($u) {
    $o += ['origin' => 'https://mail.example.com', 'host' => 'mail.example.com', 'flags' => $type === 'create' ? 0x45 : 0x05, 'n' => 0, 'more' => []];
    $client = json_encode(['type' => "webauthn.$type", 'challenge' => $challenge, 'origin' => $o['origin']] + $o['more'], JSON_UNESCAPED_SLASHES);
    $data = hash('sha256', $o['host'], true) . chr($o['flags']) . pack('N', $o['n']) . ($type === 'create' ? str_repeat("\0", 16) . pack('n', strlen($id)) . $id . 'cose' : '');
    openssl_sign($data . hash('sha256', $client, true), $sig, $key[0], OPENSSL_ALGO_SHA256);
    return ['id' => $u($id), 'client' => $u($client), 'data' => $u($data), 'sig' => $u($sig), 'key' => $u($key[1]), 'alg' => openssl_pkey_get_details($key[0])['type'] === OPENSSL_KEYTYPE_EC ? -7 : -257, 'name' => ' My phone '];
};
$k1 = $pair($ec);
$k2 = $pair($ec);
$rsa = $pair(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$weak = $pair(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);
$add = fn(array $key, string $id, array $o = []) => $fails_with(fn() => Passkeys::add($answer('create', Passkeys::startAdd()['challenge'], $key, $id, $o)));
$in = fn(array $key, string $id, array $o = [], array $swap = []) => $fails_with(fn() => Auth::passkeyLogin($swap + $answer('get', Passkeys::startLogin()['challenge'], $key, $id, $o)));
check('adding one takes the password', [$fails_with(fn() => Auth::confirm('wrong')), $fails_with(fn() => Auth::confirm('a long password'))], ['login_bad', null]);
check('none at first', [Passkeys::any(), $in($k1, 'cred-1')], [false, 'passkey_unknown']);
check('refused: another host, no owner check, plain http, weak key, wrong key type', [
    $add($k1, 'cred-1', ['host' => 'evil.example']), $add($k1, 'cred-1', ['flags' => 0x41]), $add($k1, 'cred-1', ['origin' => 'http://mail.example.com']), $add($weak, 'cred-1'),
    $fails_with(fn() => Passkeys::add(['alg' => -257] + $answer('create', Passkeys::startAdd()['challenge'], $k1, 'cred-1'))),
], array_fill(0, 5, 'passkey_bad'));
check('a passkey is added', [$add($k1, 'cred-1'), array_column(Passkeys::all(), 'name'), Passkeys::all()[0]['host']], [null, ['My phone'], 'mail.example.com']);
check('but not twice', $add($k1, 'cred-1'), 'passkey_exists');
check('the browser is told which it has', Passkeys::startAdd()['known'], [$u('cred-1')]);
$_SESSION['auth'] = null;
check('it signs in', [$in($k1, 'cred-1'), Auth::check(), Passkeys::all()[0]['used'] > 0], [null, true, true]);
check('RS256 works too', [$add($rsa, 'cred-r', ['origin' => 'http://localhost', 'host' => 'localhost']), $in($rsa, 'cred-r', ['origin' => 'http://localhost', 'host' => 'localhost'])], [null, null]);
$_SESSION['auth'] = null;
check('refused: another key, another host, no owner check, inside a frame, wrong kind', [
    $in($k2, 'cred-1'), $in($k1, 'cred-1', ['host' => 'evil.example']), $in($k1, 'cred-1', ['flags' => 0x01]), $in($k1, 'cred-1', ['more' => ['crossOrigin' => true]]),
    $fails_with(fn() => Auth::passkeyLogin($answer('create', Passkeys::startLogin()['challenge'], $k1, 'cred-1'))),
], array_fill(0, 5, 'passkey_bad'));
check('another port of the same host is another address', $in($k1, 'cred-1', ['origin' => 'https://mail.example.com:8443']), 'passkey_origin');
check('refused: rubbish and missing parts', [$in($k1, 'cred-1', [], ['sig' => '']), $in($k1, 'cred-1', [], ['data' => ['x']]), $in($k1, 'cred-1', [], ['client' => '%%'])], array_fill(0, 3, 'passkey_bad'));
$once = $answer('get', Passkeys::startLogin()['challenge'], $k1, 'cred-1');
$first = $fails_with(fn() => Auth::passkeyLogin($once));
$_SESSION['auth'] = null;
$again = $fails_with(fn() => Auth::passkeyLogin($once));
Passkeys::startLogin();
check('an answer cannot be replayed', [$first, $again, $fails_with(fn() => Auth::passkeyLogin($once)), Auth::check()], [null, 'passkey_late', 'passkey_bad', false]);
$c = Passkeys::startLogin()['challenge'];
$_SESSION['passkey']['t'] -= 301;
check('nor used late, nor for something else', [$fails_with(fn() => Auth::passkeyLogin($answer('get', $c, $k1, 'cred-1'))), $fails_with(fn() => Auth::passkeyLogin($answer('get', Passkeys::startAdd()['challenge'], $k1, 'cred-1')))], ['passkey_late', 'passkey_late']);
check('a counting device must count up', [$in($k1, 'cred-1', ['n' => 5]), $in($k1, 'cred-1', ['n' => 5]), $in($k1, 'cred-1', ['n' => 0]), $in($k1, 'cred-1', ['n' => 6])], [null, 'passkey_bad', 'passkey_bad', null]);
$epoch = Settings::get('auth_epoch');
Auth::removePasskey(Passkeys::all()[0]['id']);
check('a removed one is refused, other browsers are signed out, this one is not', [$in($k1, 'cred-1', ['n' => 7]), Settings::get('auth_epoch') !== $epoch, Auth::check()], ['passkey_unknown', true, true]);
Auth::changePassword('a long password', 'a longer password');
check('changing the password keeps passkeys', count(Passkeys::all()), 1);
Auth::setPassword('a long password');
check('a reset removes them', Passkeys::any(), false);

$docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
$_SERVER['DOCUMENT_ROOT'] = dirname($tmp);
check('storage inside the web root is checked from the browser', Api::probe(), '/' . rawurlencode(basename($tmp)) . '/probe.txt');
$_SERVER['DOCUMENT_ROOT'] = __DIR__;
check('outside it there is nothing to check', Api::probe(), null);
$_SERVER['DOCUMENT_ROOT'] = $docRoot;
check('the probe and the empty index pages exist', [str_starts_with((string) @file_get_contents("$tmp/probe.txt"), 'cithibox-probe'), array_map(fn($d) => is_file("$tmp$d/index.html"), ['', '/logs', '/uploads', '/sessions'])], [true, [true, true, true, true]]);

echo "database\n";
Schema::ensure();
check('opening it again changes nothing', count(Accounts::all()) > 0, true);
check('one file, with a name nobody can guess', [count(glob("$tmp/*.sqlite")), preg_match('~/mail-[0-9a-f]{24}\.sqlite$~', glob("$tmp/*.sqlite")[0])], [1, 1]);
$rolledBack = $fails_with(fn() => Db::tx(function () {
    Settings::set('half', 1);
    throw new AppError('stop');
}));
check('a failed change leaves nothing behind', [$rolledBack, Settings::get('half')], ['stop', null]);
$other = fn(string $code) => trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("define('CB_STORAGE', '" . str_replace('\\', '/', $tmp) . "'); define('CB_CONFIG', CB_STORAGE . '/config.php'); require '" . str_replace('\\', '/', dirname(__DIR__)) . "/src/bootstrap.php'; $code")));
Db::lock('t', 0);
Db::lock('t', 0);
Db::unlock('t');
$while = $other("echo (int) CithiBox\\Db::lock('t', 0);");
Db::unlock('t');
check('a lock keeps other requests out until it is let go', [$while, $other("echo (int) CithiBox\\Db::lock('t', 0);")], ['0', '1']);
$has = function (string $text, string $part) {
    [$cond, $args] = Db::contains($part, 't');
    return Db::val("SELECT $cond FROM (SELECT ? t)", [...$args, $text]);
};
check('capitals do not matter in search, in any alphabet', [$has('Привет, Élodie', 'привет'), $has('привет', 'Привет'), $has('Élodie', 'éLODIE'), $has('INVOICE', 'invoice'), $has('100% sure', '0% s'), $has('100 sure', '0% s')], [1, 1, 1, 1, 1, 0]);

echo "removing an account\n";
Accounts::delete($A);
check('its mail is gone', (int) Db::val('SELECT COUNT(*) FROM messages WHERE account_id=?', [$A]) + (int) Db::val('SELECT COUNT(*) FROM thread_refs WHERE account_id=?', [$A]), 0);

$log = @file_get_contents("$tmp/logs/app.log");
if ($log) {
    echo "\nlogged:\n$log";
}
echo $fails ? "\n$fails failed\n" : "\nall passed\n";
exit($fails ? 1 : 0);
