<?php
require 'config/db.php';

startSession('FENNEC_ADMIN');
$_SESSION = [];
session_destroy();
session_write_close();

startSession('FENNEC_GERANT');
$_SESSION = [];
session_destroy();
session_write_close();

header('Location: login.php');
exit;