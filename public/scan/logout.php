<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
Auth::logout();
session_start();
flash('info', 'Odhlásené.');
header('Location: login.php');
exit;
