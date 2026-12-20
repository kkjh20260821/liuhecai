<?php
namespace app\support;

/** Persistent credentials for the local administrator; business identities remain separate. */
final class AdminAuthService
{
    public function __construct(private JsonStore $store) {}
    private static function key(string $login): string { return hash('sha256', $login); }
    private static function credential(array $state, string $login): ?array
    {
        $credentials = $state['adminCredentials'] ?? [];
        if (!is_array($credentials)) throw new \RuntimeException('管理员凭据配置无效');
        $key = self::key($login);
        if (array_key_exists($key, $credentials)) {
            $row = $credentials[$key];
            if (!is_array($row) || ($row['login'] ?? null) !== $login || !is_string($row['passwordHash'] ?? null) ||
                (password_get_info($row['passwordHash'])['algoName'] ?? 'unknown') === 'unknown' ||
                !is_int($row['version'] ?? null) || $row['version'] < 1 || !is_string($row['id'] ?? null) || $row['id'] === '' ||
                !is_array($row['roles'] ?? null) || !is_array($row['permissions'] ?? null)) throw new \RuntimeException('管理员凭据配置无效');
            return $row;
        }
        // Bootstrap only an empty credential directory. Environment changes never reset saved passwords.
        if (!$credentials && hash_equals(getenv('DEMO_ADMIN_LOGIN') ?: 'admin@example.test', $login)) {
            return ['id'=>'admin:'.$login, 'login'=>$login, 'passwordHash'=>null, 'version'=>1, 'roles'=>['SUPER_ADMIN'], 'permissions'=>[]];
        }
        return null;
    }
    private static function matches(array $row, string $password): bool
    {
        return $row['passwordHash'] === null
            ? hash_equals(getenv('DEMO_ADMIN_PASSWORD') ?: 'ChangeAdmin_12345', $password)
            : password_verify($password, $row['passwordHash']);
    }
    public static function session(array $state, string $token): ?array
    {
        $row = $state['adminSessions'][$token] ?? null;
        if ($token === '' || !is_array($row) || ($row['expiresAt'] ?? 0) <= time() || !is_string($row['login'] ?? null)) return null;
        $saved = $state['adminCredentials'][self::key($row['login'])] ?? null;
        if ($saved !== null && (!is_array($saved) || ($saved['login'] ?? null) !== $row['login'] ||
            ($saved['version'] ?? null) !== ($row['credentialVersion'] ?? 1))) return null;
        if ($saved !== null) {
            if (($saved['status'] ?? 'ENABLED') !== 'ENABLED') return null;
            $row['roles']=$saved['roles'];$row['permissions']=$saved['permissions'];$row['displayName']=$saved['displayName']??$saved['login'];
            if ($business=AdminIdentity::business($state,$saved)) {
                if (($business['status']??'ACTIVE')!=='ACTIVE') return null;
                $row['businessAccountId']=$business['id'];$row['managedAccountIds']=AdminIdentity::descendants($state,$business['id']);
            }
        }
        return $row;
    }
    private static function password(mixed $value, bool $new = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || strlen($value) > 72 ||
            ($new ? strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) < 12 : $value === '')) {
            throw new \InvalidArgumentException($new ? '新密码必须不少于 6 位，且不能超过 72 字节' : '请输入有效的当前密码');
        }
        return $value;
    }
    private static function attempt(array &$state, string $kind, string $login, string $ip): array
    {
        $now = time();
        foreach ($state['adminAuthAttempts'] ?? [] as $key=>$row) if (($row['resetAt'] ?? 0) <= $now) unset($state['adminAuthAttempts'][$key]);
        $key = hash('sha256', $kind.'\0'.$login.'\0'.$ip);
        $row = $state['adminAuthAttempts'][$key] ?? ['count'=>0, 'resetAt'=>$now + max(60, (int)(getenv('AUTH_FAILURE_WINDOW_SECONDS') ?: 300))];
        return [$key, $row, $row['count'] >= max(3, (int)(getenv('AUTH_FAILURE_LIMIT') ?: 6))];
    }
    public function login(array $input, string $ip): array
    {
        if (array_diff(array_keys($input), ['username','login','password']) ||
            (isset($input['username'], $input['login']) && $input['username'] !== $input['login'])) throw new \InvalidArgumentException('管理员登录参数无效');
        $login = $input['username'] ?? $input['login'] ?? null;
        if (!is_string($login) || $login === '' || !mb_check_encoding($login, 'UTF-8') || mb_strlen($login) > 191 || str_contains($login, "\0")) throw new \InvalidArgumentException('管理员账号无效');
        $password = self::password($input['password'] ?? null);
        $result = []; $error = null;
        $this->store->update(function(array $state) use ($login,$password,$ip,&$result,&$error) {
            [$key,$attempt,$limited] = self::attempt($state,'login',$login,$ip);
            if ($limited) { $error = new AccountException('RATE_LIMITED','尝试次数过多，请稍后再试',429); return $state; }
            $credential = self::credential($state,$login);
            if (!$credential || ($credential['status']??'ENABLED')!=='ENABLED' || !self::matches($credential,$password)) {
                $attempt['count']++; $state['adminAuthAttempts'][$key] = $attempt;
                $error = new AccountException('ADMIN_FORBIDDEN','账号或密码不正确，或没有管理后台权限',403); return $state;
            }
            if ($credential['passwordHash'] === null) $credential['passwordHash'] = password_hash($password, PASSWORD_BCRYPT);
            if(isset($credential['businessAccountId']))$credential['lastLoginAt']=gmdate(DATE_ATOM);
            $state['adminCredentials'][self::key($login)] = $credential;
            unset($state['adminAuthAttempts'][$key]);
            $token = bin2hex(random_bytes(24));
            $state['adminSessions'][$token] = ['id'=>$credential['id'], 'login'=>$login, 'roles'=>$credential['roles'],
                'permissions'=>$credential['permissions'] ?? [], 'credentialVersion'=>$credential['version'], 'expiresAt'=>time()+43200];
            $result = ['token'=>$token, 'account'=>['login'=>$login,'roles'=>$credential['roles']]];
            return $state;
        });
        if ($error) throw $error;
        return $result;
    }
    public function changePassword(string $token, array $input, string $ip): array
    {
        if (!self::session($this->store->read(),$token)) throw new AccountException('AUTH_REQUIRED','管理员会话无效',401);
        if (array_diff(array_keys($input), ['currentPassword','newPassword'])) throw new \InvalidArgumentException('改密请求包含未知参数');
        $old = self::password($input['currentPassword'] ?? null); $new = self::password($input['newPassword'] ?? null,true);
        if (hash_equals($old,$new)) throw new \InvalidArgumentException('新密码不能与当前密码相同');
        $error = null;
        $this->store->update(function(array $state) use ($token,$old,$new,$ip,&$error) {
            $session = self::session($state,$token);
            if (!$session) throw new AccountException('AUTH_REQUIRED','管理员会话无效',401);
            if (!array_intersect($session['roles'] ?? [], ['SUPER_ADMIN','ADMIN'])) throw new AccountException('FORBIDDEN','当前身份不是管理员',403);
            [$key,$attempt,$limited] = self::attempt($state,'password',$session['login'],$ip);
            if ($limited) { $error = new AccountException('RATE_LIMITED','尝试次数过多，请稍后再试',429); return $state; }
            $credential = self::credential($state,$session['login']);
            if (!$credential) throw new AccountException('ADMIN_CREDENTIAL_UNAVAILABLE','该管理员尚未配置可修改的本地凭据',403);
            if (!self::matches($credential,$old)) {
                $attempt['count']++; $state['adminAuthAttempts'][$key] = $attempt;
                $error = new AccountException('CURRENT_PASSWORD_INVALID','当前密码不正确',422); return $state;
            }
            $credential['passwordHash'] = password_hash($new,PASSWORD_BCRYPT);
            $credential['version']++; $credential['passwordChangedAt'] = date(DATE_ATOM);
            if(isset($credential['businessAccountId'])){$credential['revision']=($credential['revision']??1)+1;AdminIdentity::syncBusiness($state,$credential);}
            $state['adminCredentials'][self::key($session['login'])] = $credential;
            unset($state['adminAuthAttempts'][$key]);
            foreach ($state['adminSessions'] ?? [] as $sessionToken=>$row) if (($row['login'] ?? null) === $session['login']) unset($state['adminSessions'][$sessionToken]);
            $state['adminAudit'][] = ['id'=>'admin_password_'.bin2hex(random_bytes(12)), 'actor'=>$session['login'],
                'action'=>'ADMIN_PASSWORD_CHANGED','entityId'=>$credential['id'],'createdAt'=>$credential['passwordChangedAt'],
                'ipAddress'=>filter_var($ip,FILTER_VALIDATE_IP) ? $ip : null];
            if($this->store instanceof MySqlStore&&$this->store->normalizedBillingReady()&&isset($credential['businessAccountId']))(new NormalizedBillingRepository($this->store))->mirrorAccounts($state);
            return $state;
        });
        if ($error) throw $error;
        return ['changed'=>true,'reauthenticationRequired'=>true];
    }
}
