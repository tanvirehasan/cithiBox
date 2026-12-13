<?php
declare(strict_types=1);

/** Sample mail shared by the tests and the demo. The tests ask for Bangla text, to cover non-Latin mail. */
function cb_enc(string $s): string
{
    return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

function cb_addr(string $n, string $e): string
{
    return ($n === '' ? '' : (preg_match('/[^\x20-\x7e]/', $n) ? cb_enc($n) : "\"$n\"") . ' ') . "<$e>";
}

function cb_put(FakeImap $c, string $box, float $ago, array $h, string $body, array $flags = [], string $ct = 'text/plain; charset=utf-8', string $cte = '8bit'): int
{
    static $n = 0;
    $n++;
    $t = time() - (int) $ago;
    $h += ['Date' => date('r', $t), 'Message-ID' => "<seed$n@cithi.test>", 'MIME-Version' => '1.0', 'Content-Type' => $ct, 'Content-Transfer-Encoding' => $cte];
    $raw = '';
    foreach ($h as $k => $v) {
        if ($v !== null) {
            $raw .= "$k: $v\r\n";
        }
    }
    return $c->put($box, $raw . "\r\n" . str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body)), $flags, $t);
}

function cb_png(): string
{
    $i = imagecreatetruecolor(420, 150);
    imagefill($i, 0, 0, imagecolorallocate($i, 20, 108, 46));
    imagefilledellipse($i, 210, 75, 110, 110, imagecolorallocate($i, 179, 38, 30));
    ob_start();
    imagepng($i);
    return (string) ob_get_clean();
}

function cb_mailbox(bool $bangla = false): FakeImap
{
    $t = fn(string $bn, string $en): string => $bangla ? $bn : $en;
    $H = 3600;
    $D = 86400;
    $me = cb_addr('Tanvir', 'tanvir@cithi.test');
    $png = chunk_split(base64_encode(cb_png()));
    $c = new FakeImap();
    $c->createMailbox('INBOX');
    foreach (['Sent' => '\\sent', 'Drafts' => '\\drafts', 'Trash' => '\\trash', 'Junk' => '\\junk', 'spam' => '', 'Clients' => '', 'Clients.Dhaka' => ''] as $f => $a) {
        $c->createMailbox("INBOX.$f", ['attr' => $a ? [$a] : []]);
    }

    // One conversation across Inbox and Sent
    $subj = $t('কোটেশন দরকার: ৫০টি অফিস চেয়ার', 'Quotation needed: 50 office chairs');
    $rafi = cb_addr($t('রাফি আহমেদ', 'Rafi Ahmed'), 'rafi@padmatraders.test');
    cb_put($c, 'INBOX', 2 * $D, ['From' => $rafi, 'To' => $me, 'Subject' => cb_enc($subj), 'Message-ID' => '<q1@padma.test>'], $t("আসসালামু আলাইকুম,\n\nআমাদের মিরপুর অফিসের জন্য ৫০টি চেয়ার দরকার। দাম আর ডেলিভারির সময় জানাবেন।\n\nধন্যবাদ\nরাফি", "Hello,\n\nWe need 50 chairs for our Mirpur office. Please send the price and delivery time.\n\nThanks\nRafi"), ['\\Seen']);
    cb_put($c, 'INBOX.Sent', 1.8 * $D, ['From' => $me, 'To' => $rafi, 'Subject' => cb_enc("Re: $subj"), 'Message-ID' => '<q2@cithi.test>', 'In-Reply-To' => '<q1@padma.test>', 'References' => '<q1@padma.test>'], $t("ওয়ালাইকুম আসসালাম রাফি ভাই,\n\nপ্রতিটি ৬,৮০০ টাকা, ডেলিভারি ১০ দিনে।\n\nOn Fri, 11 Dec 2026 at 10:12, রাফি wrote:\n> আমাদের মিরপুর অফিসের জন্য ৫০টি চেয়ার দরকার।\n", "Hello Rafi,\n\nBDT 6,800 each, delivered in 10 days.\n\nOn Fri, 11 Dec 2026 at 10:12, Rafi wrote:\n> We need 50 chairs for our Mirpur office.\n"), ['\\Seen']);
    $price = $t('প্রতিটি ৬,৮০০ টাকা, ডেলিভারি ১০ দিনে।', 'BDT 6,800 each, delivered in 10 days.');
    $html = '<div dir="ltr">' . $t('দাম ঠিক আছে। <b>PO</b> সংযুক্ত করলাম, আগামী রবিবার থেকে কাজ শুরু করতে পারেন।<br><br>রাফি', 'The price is fine. The <b>PO</b> is attached, please start from next Sunday.<br><br>Rafi') . '</div><br><div class="gmail_quote"><div dir="ltr" class="gmail_attr">On Sat, 12 Dec 2026 at 09:30, Tanvir &lt;tanvir@cithi.test&gt; wrote:<br></div><blockquote class="gmail_quote" style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">' . $price . '</blockquote></div>';
    cb_put($c, 'INBOX', 0.4 * $H, ['From' => $rafi, 'To' => $me, 'Cc' => cb_addr('Accounts', 'accounts@padmatraders.test'), 'Subject' => cb_enc("Re: $subj"), 'Message-ID' => '<q3@padma.test>', 'In-Reply-To' => '<q2@cithi.test>', 'References' => '<q1@padma.test> <q2@cithi.test>'],
        "--b1\nContent-Type: multipart/alternative; boundary=b2\n\n--b2\nContent-Type: text/plain; charset=utf-8\nContent-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode($t("দাম ঠিক আছে। PO সংযুক্ত করলাম, আগামী রবিবার থেকে কাজ শুরু করতে পারেন।\n\nরাফি", "The price is fine. The PO is attached, please start from next Sunday.\n\nRafi") . "\n\nOn Sat, 12 Dec 2026 at 09:30, Tanvir wrote:\n> $price")) . "\n--b2\nContent-Type: text/html; charset=utf-8\nContent-Transfer-Encoding: quoted-printable\n\n" . quoted_printable_encode($html) . "\n--b2--\n--b1\nContent-Type: application/pdf; name=\"PO-2026-118.pdf\"\nContent-Disposition: attachment; filename=\"PO-2026-118.pdf\"\nContent-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode('%PDF-1.4 ' . str_repeat('%pad ', 9000))) . "\n--b1\nContent-Type: image/png; name=\"" . cb_enc($t('অফিস লেআউট.png', 'office-layout.png')) . "\"\nContent-Disposition: attachment\nContent-Transfer-Encoding: base64\n\n" . $png . "\n--b1--\n", [], 'multipart/mixed; boundary=b1', '7bit');

    // Newsletter: inline picture, tracking pixel and hostile markup
    cb_put($c, 'INBOX', 3 * $H, ['From' => cb_addr('Hosting Support', 'support@hostpanel.test'), 'To' => $me, 'Subject' => 'Your hosting plan renews on 28 December'],
        "--r1\nContent-Type: text/html; charset=utf-8\n\n<html><head><style>.t{font-size:20px;color:#146c2e}</style><title>x</title></head><body onload=\"parent.PWNED=1\" bgcolor=\"#f4f4f4\"><table width=600 bgcolor=#ffffff cellpadding=24><tr><td><p class=t>Your plan renews soon</p><img src=\"cid:pic1\" width=420><p>Business Hosting renews on <b>28 December 2026</b>. The amount is BDT 6,500.</p><img src=\"https://tracker.example.invalid/open.gif?u=1\" width=1 height=1><p><a href=\"https://hostpanel.test/billing\">View invoice</a> <a href=\"javascript:parent.PWNED=1\">bad link</a> <a href=\"mailto:help@hostpanel.test?subject=Help\">Write to us</a></p><script>parent.PWNED=1</script><img src=x onerror=\"parent.PWNED=1\"><form action=\"https://evil.test\"><input name=p placeholder=password></form></td></tr></table></body></html>\n--r1\nContent-Type: image/png\nContent-ID: <pic1>\nContent-Disposition: inline\nContent-Transfer-Encoding: base64\n\n$png\n--r1--\n", [], 'multipart/related; boundary=r1', '7bit');

    cb_put($c, 'INBOX', 5 * $H, ['From' => cb_addr($t('নুসরাত জাহান', 'Nusrat Jahan'), 'nusrat@shishubikash.test'), 'To' => $me, 'Subject' => cb_enc($t('ওয়েবসাইটের ডিজাইন নিয়ে কিছু পরিবর্তন', 'A few changes to the website design'))], $t("হ্যালো,\n\nহোমপেজের ব্যানারটা একটু ছোট করে দেবেন? আর যোগাযোগ পাতায় ম্যাপ যোগ করতে হবে।\nলিংক: https://shishubikash.test/contact.\n\nনুসরাত", "Hello,\n\nCould you make the home page banner a little smaller? The contact page also needs a map.\nLink: https://shishubikash.test/contact.\n\nNusrat"), ['\\Flagged']);
    cb_put($c, 'INBOX', 7 * $H, ['From' => cb_addr('Daraz Seller Center', 'noreply@seller.test'), 'To' => $me, 'Subject' => '14 new orders are waiting to ship'], "Hi Tanvir,\n\nYou have 14 orders that must be shipped before 6 PM tomorrow.\n", ['\\Seen']);
    $far = cb_addr('Farhana Islam', 'farhana@northbridge.test');
    $kam = cb_addr('Kamrul Hasan', 'kamrul@northbridge.test');
    cb_put($c, 'INBOX', 9 * $H, ['From' => $far, 'To' => "$me, $kam", 'Cc' => cb_addr('Legal', 'legal@northbridge.test'), 'Subject' => 'Contract draft v3 for review', 'Message-ID' => '<k1@nb.test>'], "Hi both,\n\nPlease check clause 7 and 12 before Tuesday.\n\nFarhana");
    cb_put($c, 'INBOX', 8 * $H, ['From' => $kam, 'To' => $far, 'Cc' => $me, 'Subject' => 'Re: Contract draft v3 for review', 'Message-ID' => '<k2@nb.test>', 'In-Reply-To' => '<k1@nb.test>', 'References' => '<k1@nb.test>'], "Clause 7 looks fine. I would shorten the notice period in 12 to 30 days.\n\nKamrul");

    // Awkward ones: legacy charset, no subject or id, flowed text
    cb_put($c, 'INBOX', 1.2 * $D, ['From' => '=?ISO-8859-1?Q?Jos=E9_Garc=EDa?= <jose@iberia.test>', 'To' => $me, 'Subject' => '=?ISO-8859-1?Q?Reuni=F3n_ma=F1ana?='], "Hola, \xbfqu\xe9 tal? Nos vemos ma\xf1ana.", ['\\Seen'], 'text/plain; charset=iso-8859-1');
    cb_put($c, 'INBOX', 1.5 * $D, ['From' => 'scanner@office.test', 'To' => $me, 'Subject' => null, 'Message-ID' => null], '', ['\\Seen']);
    cb_put($c, 'INBOX', 1.6 * $D, ['From' => cb_addr('Mahmud Rana', 'mahmud@rana.test'), 'To' => $me, 'Subject' => 'Minutes from Thursday', 'Reply-To' => 'team@rana.test'], "This paragraph was wrapped by the sending \nprogram and should read as one line.\n\n-- \nMahmud", ['\\Seen'], 'text/plain; charset=utf-8; format=flowed');

    // Volume, for paging and chunked import
    $who = [['Sadia Karim', 'sadia@karim.test'], [$t('বিকাশ চৌধুরী', 'Bikash Chowdhury'), 'bikash@meghna.test'], ['GitHub', 'notifications@github.test'], ['Tanjila Akter', 'tanjila@bloom.test'], [$t('ঢাকা ওয়াসা', 'Dhaka WASA'), 'billing@wasa.test'], ['Imran Hossain', 'imran@delta.test']];
    $subs = ['Invoice %d for November', $t('মাসিক রিপোর্ট %d', 'Monthly report %d'), 'Pull request #%d merged', 'Delivery update for order %d', $t('পানির বিল নং %d', 'Water bill no. %d'), 'Meeting notes, week %d'];
    for ($i = 1; $i <= 130; $i++) {
        [$n, $e] = $who[$i % 6];
        cb_put($c, 'INBOX', 2.5 * $D + $i * 1.7 * $D, ['From' => cb_addr($n, $e), 'To' => $me, 'Subject' => cb_enc(sprintf($subs[$i % 6], 1000 + $i))], $bangla && in_array($i % 6, [1, 4], true) ? "প্রিয় গ্রাহক,\n\nবিস্তারিত নিচে দেওয়া হলো। রেফারেন্স {$i}।" : "Hello Tanvir,\n\nDetails are below. Reference $i.", $i % 9 ? ['\\Seen'] : []);
    }
    cb_put($c, 'INBOX.Junk', $D, ['From' => cb_addr('Lottery', 'win@spam.test'), 'To' => $me, 'Subject' => 'You won 1,000,000 USD!!!'], 'Click here now');
    cb_put($c, 'INBOX.Clients.Dhaka', 4 * $D, ['From' => cb_addr('Shahana Begum', 'shahana@dhakaclient.test'), 'To' => $me, 'Subject' => 'Support plan for next year'], 'Can we renew with the same terms?');
    cb_put($c, 'INBOX.Sent', 3 * $D, ['From' => $me, 'To' => cb_addr('Shahana Begum', 'shahana@dhakaclient.test'), 'Subject' => 'Proposal 2027'], 'Please find the proposal details below.', ['\\Seen']);
    return $c;
}

function cb_mailbox_info(bool $bangla = false): FakeImap
{
    $t = fn(string $bn, string $en): string => $bangla ? $bn : $en;
    $c = new FakeImap();
    $c->createMailbox('INBOX');
    $c->createMailbox('Sent');
    cb_put($c, 'INBOX', 1.1 * 3600, ['From' => cb_addr('Arif Mahmud', 'arif@startup.test'), 'To' => 'info@cithi.test', 'Subject' => 'Partnership enquiry'], "Hello,\n\nWe would like to discuss a partnership for 2027. Who should I talk to?\n\nArif");
    cb_put($c, 'INBOX', 6 * 3600, ['From' => cb_addr($t('মাহবুব আলম', 'Mahbub Alam'), 'mahbub@customer.test'), 'To' => 'info@cithi.test', 'Subject' => cb_enc($t('লগইন করতে পারছি না', 'I cannot sign in'))], $t('পাসওয়ার্ড রিসেট করেও ঢুকতে পারছি না। সাহায্য করবেন?', 'I reset my password and still cannot get in. Can you help?'));
    return $c;
}

function cb_mailbox_gmail(string $me = 'demo@gmail.com'): FakeGmail
{
    $c = new FakeGmail();
    $c->createMailbox('Work');
    $c->createMailbox('Work/Trash'); // a label that only sounds like the real one
    $put = function (array $boxes, float $ago, string $name, string $from, string $subject, string $text, array $flags = []) use ($c, $me) {
        static $n = 0;
        $n++;
        $h = ['From' => cb_addr($name, $from), 'To' => $from === $me ? 'friend@bloom.test' : $me, 'Subject' => $subject, 'Message-ID' => "<gm$n@mail.gmail.test>"];
        foreach ($boxes as $box) {
            // Same text, same headers: one message under several labels.
            cb_put($c, $box, $ago, $h, $text, $flags);
        }
    };
    $put(['INBOX', 'Work'], 3600, 'Sadia Karim', 'sadia@karim.test', 'Budget for next year', 'The sheet is ready for you.');
    $put(['INBOX'], 7200, 'GitHub', 'notifications@github.test', 'A new sign-in to your account', 'Was this you?');
    $put([FakeGmail::ALL], 9 * 86400, 'Railway Tickets', 'tickets@rail.test', 'Your ticket to Sylhet', 'Coach KA, seat 14.', ['\\Seen']);
    $put(['Work'], 12 * 86400, 'Imran Hossain', 'imran@delta.test', 'Signed agreement', 'The signed copy, for your records.', ['\\Seen']);
    $put(['[Gmail]/Sent Mail'], 86400, 'Tanvir', $me, 'Lunch on Friday', 'Shall we say one?', ['\\Seen']);
    $put(['[Gmail]/Spam'], 86400, 'Prize Desk', 'win@spam.test', 'Claim your prize', 'Click here.');
    return $c;
}
/** Outlook.com lists its calendar and the like next to the mail folders. */
function cb_mailbox_outlook(string $me = 'demo@outlook.com'): FakeImap
{
    $c = new FakeImap();
    foreach (['INBOX' => '', 'Archive' => '', 'Calendar' => '', 'Calendar.Birthdays' => '', 'Contacts' => '', 'Deleted' => '\\Trash', 'Drafts' => '\\Drafts', 'Junk' => '\\Junk', 'Notes' => '', 'Outbox' => '', 'Receipts' => '', 'Sent' => '\\Sent', 'Tasks' => ''] as $name => $attr) {
        $c->createMailbox($name, ['attr' => $attr ? [$attr] : []]);
    }
    cb_put($c, 'INBOX', 1800, ['From' => cb_addr('Sadia Karim', 'sadia@karim.test'), 'To' => $me, 'Subject' => 'Photos from the trip'], 'I have put them all in one folder.');
    cb_put($c, 'Receipts', 5 * 86400, ['From' => cb_addr('Book Shop', 'orders@books.test'), 'To' => $me, 'Subject' => 'Your receipt'], 'Two books, BDT 940.', ['\\Seen']);
    cb_put($c, 'Calendar', 3600, ['From' => cb_addr('Calendar', $me), 'To' => $me, 'Subject' => 'Dentist'], 'Not a mail.');
    return $c;
}

/** Stands in for Microsoft's token endpoint. The "code" is simply the address that signs in. */
function cb_microsoft(string $url, array $form): string
{
    if ($form['grant_type'] === 'refresh_token') {
        return $form['refresh_token'] === 'revoked'
            ? '{"error":"invalid_grant","error_description":"AADSTS70000: The grant is revoked. Trace ID: 1"}'
            : json_encode(['access_token' => 'renewed', 'refresh_token' => 'refresh-2', 'expires_in' => 3600]);
    }
    if ($form['code'] === 'web') {
        return '{"error":"invalid_client","error_description":"AADSTS7000218: The request body must contain client_secret. Trace ID: 1"}';
    }
    $personal = !str_ends_with($form['code'], '.test');
    $claims = ['preferred_username' => $form['code'], 'email' => $form['code'], 'name' => 'Tanvir', 'tid' => $personal ? '9188040d-6c67-4c5b-b112-36a304b66dad' : 'some-company'];
    return json_encode(['access_token' => 'first', 'refresh_token' => 'refresh-1', 'expires_in' => 3600, 'id_token' => 'x.' . rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=') . '.x']);
}
