<?php
// Copy to config.php and edit. The defaults match a fresh XAMPP install.
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'cithibox',   // created automatically if the user is allowed to
        'user' => 'root',
        'pass' => '',
    ],

    // Used for before:/after: searches and the log file.
    'timezone' => 'Asia/Dhaka',

    // How far back the first import goes, per folder. 0 = the whole mailbox.
    'max_messages_per_folder' => 0,

    // Largest single attachment, in megabytes.
    'max_attachment_mb' => 25,

    // Writes raw IMAP traffic to storage/logs/imap.log. Contains mail content;
    // turn on only while chasing a problem.
    'imap_debug' => false,
];
