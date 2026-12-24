# cithiBox

A self-hosted mail cockpit: every mailbox you own in one Gmail-like inbox. Plain PHP and SQLite, no database server, no build step, runs on XAMPP or ordinary PHP hosting. The interface is in English, and can be switched to Bangla in the settings.

![Inbox with two accounts, showing made-up mail](docs/screenshot.png)

## Features

- One inbox for several IMAP accounts, colour-coded, or one account at a time
- Conversations, stars, archive, spam, trash and moving between folders, with undo
- Compose, reply, forward, attachments, signatures, autosaved drafts and a 5-second undo for sending
- Fast search from a local copy, in any language
- Mail servers are found automatically for most providers
- Works on phones

## Requirements

- PHP 8.1 or newer (developed on 8.2) with `openssl`, `pdo_sqlite`, `mbstring`, `iconv`, `fileinfo` and `sodium`. XAMPP ships `sodium` switched off: remove the `;` before `extension=sodium` in `php.ini` and restart Apache.
- Apache with `mod_rewrite` and `AllowOverride All`
- [Composer](https://getcomposer.org/)

## Install

```
git clone https://github.com/tanvirehasan/cithiBox.git
cd cithiBox
composer install --no-dev
```

1. Put the folder in your web root (`htdocs` on XAMPP).
2. Copy `config.sample.php` to `config.php`. Write a phrase of your own, 10 characters or more, as `setup_key`.
3. Open `http://localhost/cithiBox/`, type the setup key, choose your password, and add your first mailbox.

Only someone who can edit `config.php` knows the setup key, so nobody can claim a fresh install from the web. Each key works once.

**Forgot the password?** Write a new setup key in `config.php` and open cithiBox: it offers a new password. In a terminal, `php bin/password.php` does the same (on XAMPP for Windows: `D:\xampp\php\php.exe bin\password.php`). Either way every browser is signed out, every passkey is removed, and any lock-out after wrong guesses is lifted.

**Passkeys:** under Settings → Security you can add a passkey and from then on open cithiBox with your fingerprint, face or device PIN. The password keeps working. A passkey belongs to the address it was made at, and browsers only allow them over HTTPS or on `localhost`, not at a bare IP address.

If the servers are not found automatically, cPanel lists them under Email Accounts → **Connect Devices**.

### Gmail

Choose **Gmail** when adding the account. Google does not accept your normal password here, so you need an [App Password](https://support.google.com/accounts/answer/185833):

1. Turn on [2-Step Verification](https://myaccount.google.com/signinoptions/twosv).
2. Create an [App Password](https://myaccount.google.com/apppasswords) and paste its 16 letters into cithiBox.

This also works for Google Workspace addresses on your own domain, unless the administrator has switched off App Passwords or IMAP. Changing your Google password cancels existing App Passwords.

Gmail labels appear as folders. **Archive** is everything in All Mail that is not in Inbox, Sent or Drafts. Archiving a message, or moving it back to the inbox, keeps its labels.

### Outlook.com, Hotmail and Microsoft 365

Microsoft no longer accepts passwords from mail apps. You sign in on Microsoft's own page instead, and cithiBox keeps an encrypted token. Microsoft only allows this for registered apps, so register your copy once:

1. Open [App registrations](https://go.microsoft.com/fwlink/?linkid=2083908) and choose **New registration**. This needs an Azure account; the free one is enough.
2. Name it cithiBox. Under **Supported account types** choose **Any Entra ID Tenant + Personal Microsoft accounts**.
3. Under **Authentication**, add a redirect URI for **Mobile and desktop applications**. Enter the address cithiBox shows you, for example `http://localhost/cithiBox/oauth.html`. Microsoft only accepts `http://localhost` or `https`.
4. Choose **Outlook** when adding the account in cithiBox, paste the **Application (client) ID**, and sign in.

No client secret is needed. For Outlook.com and Hotmail, first turn on **Let devices and apps use IMAP** in Outlook.com, under Settings → Mail → Forwarding and IMAP.

Microsoft does not let every mailbox send through other apps. If yours is refused, the account is added for reading only. Work and school accounts may also need their administrator's approval.

## Desktop app for Windows

The same cithiBox in a window of its own, with PHP inside: no XAMPP, no web server, no password. Whoever is signed in to Windows is the owner. It keeps checking mail from the tray, can start with Windows, and shows a notice for new mail. Everything is stored in `%APPDATA%\cithiBox`, apart from any web install.

To build it you need Windows, [Node.js](https://nodejs.org/) 22 or newer and Composer:

```
cd desktop
npm install
npm start          # try it
npm run dist       # makes dist/cithiBox-Setup-x.y.z.exe
```

The build downloads Electron, PHP (checked against a known checksum) and the certificate list from curl.se. The installer is not signed, so Windows SmartScreen warns about an unknown publisher. The app does not update itself.

## Before you rely on it

- **Your mail stays on the mail server.** cithiBox keeps a copy in `storage/`, in one SQLite file. Deleting or moving a message here does the same on the server.
- **Back up `storage/key.php`.** It encrypts the saved mailbox passwords. Without it you have to enter them again.
- **On the internet, follow [Putting it on a server](#putting-it-on-a-server)**: its own subdomain, the web root at `public/`, and HTTPS.
- It is built for one owner, not for several users.
- The project is young. It has been used with few real mail servers so far, so try it on a less important mailbox first.

Errors are written to `storage/logs/app.log`.

## Putting it on a server

cithiBox holds the keys to every mailbox you connect, so set it up with care.

1. **Give it its own subdomain**, such as `mail.example.com`, and point the subdomain's document root at the `public/` folder. Keep everything else outside the web root. On cPanel: Domains → Create A New Domain, untick "Share document root", and enter for example `/home/USER/cithiBox/public`.
2. **Copy the code** with `git clone` over SSH, or upload a zip. Run `composer install --no-dev`, or upload the `vendor/` folder with the rest. Do not copy `config.php` or `storage/` from another machine.
3. **Copy `config.sample.php` to `config.php`** and write a setup key there. There is no database to create: the web server only has to be able to write to `storage/`, which should be on a local disk, not a network share.
4. **Turn on HTTPS and force it** (cPanel → SSL/TLS Status for AutoSSL, and Domains → Force HTTPS Redirect).
5. **Choose a password right away.** Open the site, type the setup key from `config.php`, and choose your password. Or run `php bin/password.php` in a terminal, as the site's own user (cPanel → Terminal, or SSH as the cPanel user), never as root: the files it creates would not be writable for the site. If a red warning appears at the top of the page, the web server is showing `storage/` to anyone: fix the document root before you add a mailbox.
6. **Fetch mail in the background** with a cron job every five minutes:
   `php /home/USER/cithiBox/bin/sync.php > /dev/null 2>&1`
   Use the PHP binary your host names for the command line, for example `/usr/local/bin/php` or `/opt/cpanel/ea-php82/root/usr/bin/php`.
7. **Check that outgoing mail can leave.** Many hosts block PHP from opening ports 465 and 587 to other servers (WHM → Security Center → SMTP Restrictions, or a CSF firewall). Reading needs port 993 to the mail servers.
8. **For Outlook**, add `https://mail.example.com/oauth.html` as a redirect URI in your app registration, under Mobile and desktop applications.
9. **Back up the whole `storage/` folder**: the mail store (`mail-….sqlite`, with its `-wal` file if there is one) and `key.php`, which unlocks the saved passwords. Copy it while cithiBox is not in use. Anyone who has both can read your mail and your mailbox passwords, so keep the copy private.

Check afterwards that these addresses give an error and never a file: `/storage/key.php`, `/storage/sessions/`, `/config.php`, `/composer.json`, `/vendor/autoload.php`. With the document root at `public/` they do not exist at all. If you cannot change the document root and install cithiBox inside `public_html`, the `.htaccess` files must be honoured (Apache with `AllowOverride All`), or these files are exposed. cithiBox shows a red warning when it can tell.

PHP needs `upload_max_filesize` and `post_max_size` above the attachment limit in `config.php` (25 MB by default).

## Search

`from:rafi` · `to:accounts` · `subject:invoice` · `has:attachment` · `is:unread` · `is:starred` · `in:spam` · `after:2026-12-01` · `before:2026-12-31` · `"exact phrase"`

## Keyboard

| Key | Action | Key | Action |
|---|---|---|---|
| `c` | Compose | `r` / `a` / `f` | Reply / reply all / forward |
| `/` | Search | `e` | Archive |
| `j` / `k` | Down / up | `#` | Delete |
| `o` | Open | `!` | Spam |
| `u` | Back to the list | `s` | Star |
| `x` | Select | `Shift+I` / `Shift+U` | Mark read / unread |
| `Ctrl+Enter` | Send | | |

## Fetching mail with the browser closed

Optional. Run this every few minutes from cron or Windows Task Scheduler:

```
php /path/to/cithiBox/bin/sync.php
```

## Development

```
php tests/run.php                                 # backend tests, in a temporary folder
php -S 127.0.0.1:8099 -t public tests/demo.php    # the whole app on made-up mail, password demo1234
```

Neither one connects to a mail server.

| File | Purpose |
|---|---|
| `src/Sync.php` | IMAP to the local store, conversation threading |
| `src/Messages.php` | Lists, search, archive, delete, move |
| `src/Body.php` | Message text and attachments |
| `src/Mailer.php` | Drafts and sending |
| `src/Auth.php`, `src/Passkeys.php` | Signing in to cithiBox |
| `desktop/` | The Windows app: window, tray and its local PHP server |
| `src/Accounts.php` | Accounts and server detection |
| `src/Microsoft.php` | Signing in to Outlook.com and Microsoft 365 |
| `public/assets/js/mailview.js` | Showing untrusted HTML mail safely |
| `public/assets/js/i18n.js` | Interface text |

Bug reports and pull requests are welcome. Please remove addresses, passwords and mail content from logs before posting them.

## License

[MIT](LICENSE).

Bundled: [DOMPurify](https://github.com/cure53/DOMPurify) ([Apache 2.0](LICENSES/Apache-2.0.txt) or MPL 2.0), [Material Symbols](https://github.com/google/material-design-icons) ([Apache 2.0](LICENSES/Apache-2.0.txt)), [Anek Bangla](https://github.com/EkType/Anek) ([OFL 1.1](public/assets/fonts/LICENSE-anek-bangla.txt)).
Installed by Composer: [Horde IMAP Client](https://github.com/bytestream/Imap_Client) and [PHPMailer](https://github.com/PHPMailer/PHPMailer) (both LGPL 2.1).
