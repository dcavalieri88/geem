<?php
// SPDX-License-Identifier: AGPL-3.0-only
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
} else {
    header('Location: login.php');
}
exit;
