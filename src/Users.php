<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
final class Users {
    public function __construct(private PDO $db) {}
    public function register(string $name, string $username, string $password, bool $demo = false): array {
        $name = trim($name); $username = strtolower(trim($username));
        $length = preg_match_all('/./us', $name);
        if ($length === false || $length < 1 || $length > 40) { throw new GameError('名稱請填寫 1–40 個字。', 'invalid_name'); }
        if (!preg_match('/^.{1,40}$/usD',$username) || preg_match('/\p{Cc}/u',$username)) { throw new GameError('名稱請填寫 1–40 個字，且不可包含控制字元。','invalid_username'); }
        if (strlen($password)<8 || strlen($password)>128) { throw new GameError('密碼請使用 8–128 個字元。','invalid_password'); }
        try {
            $q=$this->db->prepare('INSERT INTO users(name,username,password_hash,is_demo) VALUES(?,?,?,?)');
            $q->execute([$name,$username,password_hash($password,PASSWORD_ARGON2ID),(int)$demo]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1]??null)===1062) { throw new GameError('此名稱已被使用，名稱不可重複；請改用其他名稱或登入。','username_exists',409); }
            throw $e;
        }
        return $this->get((int)$this->db->lastInsertId());
    }
    /**
     * A player by name only (2026-12-08): nothing to fill in and no password to forget. The browser's session is the only
     * way back in, so the hash is one that no password matches. A taken name gets a number, an empty one becomes 玩家1234.
     */
    public function quick(string $name): array {
        $name=trim(preg_replace('/[\p{C}\s]+/u',' ',$name)??'');
        if(!preg_match('/^.{0,12}$/usD',$name))throw new GameError('名字最多 12 個字。','invalid_name');
        for($try=0;$try<12;$try++){
            $candidate=$name===''?'玩家'.random_int(1000,9999):($try===0?$name:$name.random_int(2,$try<6?99:9999));
            try{$this->db->prepare('INSERT INTO users(name,username,password_hash) VALUES(?,?,?)')->execute([$candidate,strtolower($candidate),self::NO_PASSWORD]);return $this->get((int)$this->db->lastInsertId());}
            catch(\PDOException $e){if(($e->errorInfo[1]??null)!==1062)throw $e;}
        }
        throw new GameError('這個名字很多人用，換一個試試。','username_exists',409);
    }
    public const NO_PASSWORD='!';
    public function login(string $username, string $password): array {
        $q=$this->db->prepare('SELECT id, password_hash, is_demo, username FROM users WHERE username=?'); $q->execute([strtolower(trim($username))]); $user=$q->fetch(PDO::FETCH_ASSOC);
        // Always perform a password check, including unknown accounts.
        $hash=$user['password_hash']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $legacyTooLong=str_starts_with($hash,'$2y$') && strlen($password)>72;
        if (!password_verify($password,$hash) || !$user || $legacyTooLong || $user['is_demo'] || $user['username']===null) { throw new GameError('名稱或密碼不正確。','bad_login',401); }
        if(password_needs_rehash($hash,PASSWORD_ARGON2ID)) {
            $rehash=$this->db->prepare('UPDATE users SET password_hash=? WHERE id=?');
            $rehash->execute([password_hash($password,PASSWORD_ARGON2ID),$user['id']]);
        }
        return $this->get((int)$user['id']);
    }
    public function get(int $id): ?array {
        $q=$this->db->prepare('SELECT id,name,username,is_demo,role,avatar,password_hash=\'!\' AS quick FROM users WHERE id=?'); $q->execute([$id]); $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $row['id']=(int)$row['id']; $row['is_demo']=(bool)$row['is_demo'];$row['quick']=(bool)$row['quick']; return $row;
    }
}
