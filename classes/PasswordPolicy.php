<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/../config/database.php';
class PasswordPolicy {
    public const MIN_LENGTH = 12;
    public const HISTORY = 5;
    public static function ensureSchema(): void {
        $pdo=DB::pdo();
        foreach(['must_change_password'=>"TINYINT(1) NOT NULL DEFAULT 0",'password_changed_at'=>"DATETIME NULL"] as $col=>$def){
            $stmt=$pdo->query("SHOW COLUMNS FROM users LIKE '" . $col . "'");
            if(!$stmt->fetch())$pdo->exec("ALTER TABLE users ADD COLUMN `$col` $def");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_password_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,password_hash VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX idx_pwd_history_user(user_id,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    public static function validate(string $password, string $username=''): ?string {
        if(strlen($password)<self::MIN_LENGTH)return 'La password deve contenere almeno 12 caratteri. Usa una passphrase lunga e unica.';
        if(preg_match('/^(.)\1+$/',$password))return 'La password e troppo semplice.';
        $lower=strtolower($password);
        foreach(['password','geem','123456','qwerty','admin'] as $bad)if(str_contains($lower,$bad))return 'La password contiene una parola troppo prevedibile.';
        if($username!==''&&str_contains($lower,strtolower($username)))return 'La password non deve contenere lo username.';
        return null;
    }
    public static function isReused(int $userId,string $password): bool {
        self::ensureSchema();$pdo=DB::pdo();
        $stmt=$pdo->prepare('SELECT password FROM users WHERE id=?');$stmt->execute([$userId]);$current=$stmt->fetchColumn();
        if($current&&password_verify($password,(string)$current))return true;
        $stmt=$pdo->prepare('SELECT password_hash FROM user_password_history WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT '.self::HISTORY);
        $stmt->execute([$userId]);
        foreach($stmt->fetchAll(PDO::FETCH_COLUMN) as $hash)if(password_verify($password,(string)$hash))return true;
        return false;
    }
    public static function setPassword(int $userId,string $password,bool $forceChange): void {
        self::ensureSchema();$pdo=DB::pdo();$pdo->beginTransaction();
        try{
            $stmt=$pdo->prepare('SELECT password FROM users WHERE id=? FOR UPDATE');$stmt->execute([$userId]);$old=$stmt->fetchColumn();
            if($old)$pdo->prepare('INSERT INTO user_password_history(user_id,password_hash) VALUES(?,?)')->execute([$userId,$old]);
            $pdo->prepare('UPDATE users SET password=?,must_change_password=?,password_changed_at=NOW() WHERE id=?')
                ->execute([password_hash($password,PASSWORD_DEFAULT),$forceChange?1:0,$userId]);
            $pdo->prepare('DELETE FROM user_password_history WHERE user_id=? AND id NOT IN (SELECT id FROM (SELECT id FROM user_password_history WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 10) x)')
                ->execute([$userId,$userId]);
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function forceChange(int $userId): void {self::ensureSchema();DB::pdo()->prepare('UPDATE users SET must_change_password=1 WHERE id=?')->execute([$userId]);}
    public static function mustChange(int $userId): bool {self::ensureSchema();$s=DB::pdo()->prepare('SELECT must_change_password FROM users WHERE id=?');$s->execute([$userId]);return (bool)$s->fetchColumn();}
}
