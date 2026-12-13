# cithiBox

[English](README.md) · **বাংলা**

নিজের সব মেইল এক জায়গা থেকে দেখা, খোঁজা ও পাঠানোর ওয়েব অ্যাপ। XAMPP বা যেকোনো PHP হোস্টিংয়ে চলে।

![দুটি অ্যাকাউন্টের ইনবক্স, সব মেইল বানানো](docs/screenshot.png)

## চালু করা

লাগবে PHP 8.1 বা নতুন, MySQL/MariaDB, Apache আর [Composer](https://getcomposer.org/)। XAMPP-এ `sodium` বন্ধ থাকে: `php.ini`-তে `extension=sodium`-এর আগের `;` মুছে Apache আবার চালু করুন।

`htdocs` ফোল্ডারে গিয়ে চালান:

    git clone https://github.com/tanvirehasan/cithiBox.git
    cd cithiBox
    composer install --no-dev

তারপর:

1. XAMPP Control Panel থেকে **Apache** ও **MySQL** চালু করুন।
2. ব্রাউজারে খুলুন: http://localhost/cithiBox/
3. cithiBox-এর জন্য একটি পাসওয়ার্ড ঠিক করুন।
4. ওয়েবমেইলের ঠিকানা ও পাসওয়ার্ড দিয়ে অ্যাকাউন্ট যোগ করুন।

ডাটাবেস `cithibox` নিজে থেকে তৈরি হয়। MySQL-এর পাসওয়ার্ড থাকলে আগে `config.sample.php` কপি করে `config.php` বানান এবং সেখানে লিখুন।

সার্ভার নিজে থেকে না পেলে cPanel → Email Accounts → **Connect Devices** পাতায় IMAP ও SMTP সার্ভারের নাম পাবেন।

Gmail-এ [App Password](https://support.google.com/accounts/answer/185833) লাগে। Outlook/Hotmail এখনো চলে না।

## দরকারি কথা

- **মূল মেইল সার্ভারেই থাকে।** cithiBox একটি কপি MySQL-এ রাখে, যাতে লিস্ট ও সার্চ দ্রুত হয়। এখানে মুছলে বা সরালে সার্ভারেও তাই হয়।
- **`storage/key.php` ব্যাকআপ রাখুন।** মেইলের পাসওয়ার্ড এই চাবি দিয়ে এনক্রিপ্ট করা। হারালে পাসওয়ার্ড আবার দিতে হবে।
- **ইন্টারনেটে রাখলে HTTPS বাধ্যতামূলক।** আর `AllowOverride All` (বা সমতুল্য) চালু থাকতে হবে, যাতে `.htaccess` ভেতরের ফাইল আটকে রাখতে পারে।
- সমস্যা হলে `storage/logs/app.log` দেখুন।

## সার্চ

`from:rafi` · `to:accounts` · `subject:invoice` · `has:attachment` · `is:unread` · `is:starred` · `in:spam` · `after:2026-12-01` · `before:2026-12-31` · `"পুরো বাক্য"`

## কিবোর্ড

| কি | কাজ | কি | কাজ |
|---|---|---|---|
| `c` | নতুন মেইল | `r` / `a` / `f` | উত্তর / সবাইকে / ফরওয়ার্ড |
| `/` | সার্চ | `e` | আর্কাইভ |
| `j` / `k` | নিচে / উপরে | `#` | মুছুন |
| `o` | খুলুন | `!` | স্প্যাম |
| `u` | তালিকায় ফিরুন | `s` | তারকা |
| `x` | বাছাই | `Shift+I` / `Shift+U` | পড়া / না-পড়া |
| `Ctrl+Enter` | পাঠান | | |

## ব্রাউজার বন্ধ থাকলেও মেইল আনা (ঐচ্ছিক)

Windows Task Scheduler-এ প্রতি ৫ মিনিটে চালান:

    D:\xampp\php\php.exe D:\xampp\htdocs\cithiBox\bin\sync.php

## ডেভেলপারের জন্য

    php tests/run.php                                    # ব্যাকএন্ড টেস্ট, নিজস্ব ডাটাবেসে
    php -S 127.0.0.1:8099 -t public tests/demo.php       # বানানো মেইল দিয়ে পুরো অ্যাপ

| ফাইল | কাজ |
|---|---|
| `src/Sync.php` | IMAP থেকে MySQL-এ আনা, কথোপকথন জোড়া লাগানো |
| `src/Messages.php` | লিস্ট, সার্চ, আর্কাইভ/মোছা/সরানো |
| `src/Body.php` | মেইলের লেখা ও অ্যাটাচমেন্ট বের করা |
| `src/Mailer.php` | খসড়া ও পাঠানো |
| `src/Accounts.php` | অ্যাকাউন্ট, সার্ভার খুঁজে বের করা |
| `public/assets/js/mailview.js` | অচেনা HTML মেইল নিরাপদে দেখানো |
| `public/assets/js/i18n.js` | বাংলা ও ইংরেজি লেখা |

## লাইসেন্স

[MIT](LICENSE)। ব্যবহৃত লাইব্রেরি: Horde IMAP Client ও PHPMailer (LGPL 2.1), DOMPurify (Apache 2.0 / MPL 2.0), Material Symbols (Apache 2.0), Anek Bangla (OFL)।
