<?php
$tz = (string) getenv('CB_TZ');
return ['timezone' => in_array($tz, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true) ? $tz : 'UTC'] + require dirname(__DIR__) . '/config.sample.php';
