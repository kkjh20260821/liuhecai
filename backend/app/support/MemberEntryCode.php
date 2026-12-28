<?php
namespace app\support;

/** Separate from login passwords. The first step has no username, so codes must be unique. */
final class MemberEntryCode
{
    public static function shared(): string { return getenv('DEMO_ACCESS_CODE') ?: 'local-demo-gate'; }

    public static function configured(array $state,string $id): bool
    {
        return isset($state['memberEntryCodes'][$id]['digest']);
    }

    public static function revision(array $state,string $id): int
    {
        return $state['memberEntryCodes'][$id]['revision'] ?? 0;
    }

    public static function validate(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value)<6 || strlen($value)>72
            || preg_match('/^\s|\s$|\p{Cc}/u',$value)) {
            throw new \InvalidArgumentException('入口口令至少 6 个字符，最多 72 个 UTF-8 字节，首尾不得有空白');
        }
        if (hash_equals(self::shared(),$value)) throw new \InvalidArgumentException('独立入口口令须与公共口令不同');
        return $value;
    }

    // One slow derivation per lookup, independent of the number of members. Salt is unique to this installation.
    public static function derive(string $code,string $salt): string
    {
        return hash_pbkdf2('sha256',$code,'dfh:member-entry:v1:'.$salt,600000,64);
    }

    public static function owner(array $state,string $digest): ?string
    {
        foreach ($state['memberEntryCodes']??[] as $id=>$entry) {
            if (isset($entry['digest']) && hash_equals($entry['digest'],$digest)) return (string)$id;
        }
        return null;
    }

    /** The caller authenticates the operator and holds the root write transaction. */
    public static function change(array &$state,string $id,?string $code): void
    {
        $next=['revision'=>self::revision($state,$id)+1];
        if ($code!==null) {
            self::validate($code);
            $state['memberEntrySalt']??=bin2hex(random_bytes(32));
            $digest=self::derive($code,$state['memberEntrySalt']);
            $other=self::owner($state,$digest);
            if ($other!==null && $other!==$id) throw new AccountException('ENTRY_CODE_UNAVAILABLE','该入口口令不可用，请更换',422);
            $next['digest']=$digest;
        }
        $state['memberEntryCodes'][$id]=$next;
        foreach ($state['gateSessions']??[] as $key=>$gate) {
            if (is_array($gate) && ($gate['accountId']??null)===$id) unset($state['gateSessions'][$key]);
        }
    }

    public static function permits(array $state,mixed $gate,string $id): bool
    {
        if (!is_array($gate)) return !self::configured($state,$id); // Legacy or shared grant.
        return ($gate['accountId']??null)===$id && self::configured($state,$id)
            && ($gate['revision']??null)===self::revision($state,$id);
    }
}
