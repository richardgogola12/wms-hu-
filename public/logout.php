<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
Auth::logout();
session_start();
flash('info', 'Boli ste úspešne odhlásený.');
redirect('login.php');
