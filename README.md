# cithiBox

A self-hosted mail cockpit: every mailbox you own in one Gmail-like inbox. Plain PHP and MySQL, no build step, runs on XAMPP or ordinary PHP hosting. The interface is in English, and can be switched to Bangla in the settings.

![Inbox with two accounts, showing made-up mail](docs/screenshot.png)

## Features

- One inbox for several IMAP accounts, colour-coded, or one account at a time
- Conversations, stars, archive, spam, trash and moving between folders, with undo
- Compose, reply, forward, attachments, signatures, autosaved drafts and a 5-second undo for sending
- Fast search from a local copy, in any language
- Mail servers are found automatically for most providers
- Works on phones

## Requirements

- PHP 8.1 or newer (developed on 8.2) with `openssl`, `pdo_mysql`, `mbstring`, `iconv`, `fileinfo` and `sodium`. XAMPP ships `sodium` switched off: remove the `;` before `extension=sodium` in `php.ini` and restart Apache.
- MySQL or MariaDB
- Apache with `mod_rewrite` and `AllowOverride All`
- [Composer](https://getcomposer.org/)

## Install

```
git clone https://github.com/tanvirehasan/cithiBox.git
cd cithiBox
composer install --no-dev
```

1. Put the folder in your web root (`htdocs` on XAMPP).
2. If MySQL is not on `127.0.0.1` as `root` without a password, copy `config.sample.php` to `config.php` and edit it. The database is created on first use.
3. Open `http://localhost/cithiBox/`, choose a password, and add your first mailbox.

If the servers are not found automatically, cPanel lists them under Email Accounts → **Connect Devices**.

### Gmail

Choose **Gmail** when adding the account. Google does not accept your normal password here, so you need an [App Password](https://support.google.com/accounts/answer/185833):

1. Turn on [2-Step Verification](https://myaccount.google.com/signinoptions/twosv).
2. Create an [App Password](https://myaccount.google.com/apppasswords) and paste its 16 letters into cithiBox.

This also works for Google Workspace addresses on your own domain, unless the administrator has switched off App Passwords or IMAP. Changing your Google password cancels existing App Passwords.

Gmail labels appear as folders. **Archive** is everything in All Mail that is not in Inbox, Sent or Drafts. Archiving a message, or moving it back to the inbox, keeps its labels.

### Outlook.com and Hotmail

Not supported yet, because Microsoft requires OAuth sign-in.

## Before you rely on it

- **Your mail stays on the mail server.** cithiBox keeps a copy in MySQL. Deleting or moving a message here does the same on the server.
- **Back up `storage/key.php`.** It encrypts the saved mailbox passwords. Without it you have to enter them again.
- **Use HTTPS on anything other than localhost.**
- `.htaccess` keeps `src/`, `storage/` and the rest out of reach. On nginx or another server, point the web root at `public/` instead.
- It is built for one owner, not for several users.
- The project is young. It has been used with few real mail servers so far, so try it on a less important mailbox first.

Errors are written to `storage/logs/app.log`.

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
php tests/run.php                                 # backend tests, in their own database
php -S 127.0.0.1:8099 -t public tests/demo.php    # the whole app on made-up mail
```

Neither one connects to a mail server. Both need MySQL.

| File | Purpose |
|---|---|
| `src/Sync.php` | IMAP to MySQL, conversation threading |
| `src/Messages.php` | Lists, search, archive, delete, move |
| `src/Body.php` | Message text and attachments |
| `src/Mailer.php` | Drafts and sending |
| `src/Accounts.php` | Accounts and server detection |
| `public/assets/js/mailview.js` | Showing untrusted HTML mail safely |
| `public/assets/js/i18n.js` | Interface text |

Bug reports and pull requests are welcome. Please remove addresses, passwords and mail content from logs before posting them.

## License

[MIT](LICENSE).

Bundled: [DOMPurify](https://github.com/cure53/DOMPurify) ([Apache 2.0](LICENSES/Apache-2.0.txt) or MPL 2.0), [Material Symbols](https://github.com/google/material-design-icons) ([Apache 2.0](LICENSES/Apache-2.0.txt)), [Anek Bangla](https://github.com/EkType/Anek) ([OFL 1.1](public/assets/fonts/LICENSE-anek-bangla.txt)).
Installed by Composer: [Horde IMAP Client](https://github.com/bytestream/Imap_Client) and [PHPMailer](https://github.com/PHPMailer/PHPMailer) (both LGPL 2.1).
