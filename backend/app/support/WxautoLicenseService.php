<?php
namespace app\support;

/**
 * Channel C (wxauto protocol) license distribution.
 *
 * The shipped chatbot_server.exe verifies license tokens with an embedded RSA
 * public key (VerifyPKCS1v15), so the API cannot mint tokens. Operators upload a
 * vendor-issued license cache (from the reference client's
 * wxauto-go-license.json) per machine id; collection desktops fetch it here and
 * persist it locally before starting the protocol service.
 */
final class WxautoLicenseService
{
    private const MAX_TOKEN = 131072;

    public function __construct(private JsonStore $store) {}

    private static function machineId(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_.:-]{16,1024}$/', $value)) {
            throw new \InvalidArgumentException('机器标识格式无效');
        }
        return $value;
    }

    private static function token(mixed $value): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_TOKEN
            || preg_match('/[\r\n\0]/', $value)) {
            throw new \InvalidArgumentException('授权令牌格式无效');
        }
        return $value;
    }

    private static function entry(array $input): array
    {
        if (!is_array($input) || array_diff(array_keys($input),
            ['machineId', 'licenseToken', 'expiresAt', 'graceUntil', 'keyId', 'label'])) {
            throw new \InvalidArgumentException('授权参数无效');
        }
        $machineId = self::machineId($input['machineId'] ?? null);
        $token = self::token($input['licenseToken'] ?? null);
        $row = ['machineId' => $machineId, 'licenseToken' => $token, 'updatedAt' => date('Y-m-d H:i:s')];
        foreach (['expiresAt', 'graceUntil', 'keyId'] as $field) {
            $value = $input[$field] ?? '';
            if ($value !== null && $value !== '' && (!is_string($value) || mb_strlen($value) > 64 || str_contains($value, "\0"))) {
                throw new \InvalidArgumentException('授权期限字段无效');
            }
            $row[$field] = is_string($value) ? trim($value) : '';
        }
        $label = $input['label'] ?? '';
        if ($label !== null && $label !== '' && (!is_string($label) || mb_strlen($label) > 64 || str_contains($label, "\0"))) {
            throw new \InvalidArgumentException('备注过长');
        }
        $row['label'] = is_string($label) ? trim($label) : '';
        return $row;
    }

    private static function audit(array &$state, string $actor, string $action, string $machineId, string $detail = ''): void
    {
        $state['wxautoLicenseAudit'] ??= [];
        array_unshift($state['wxautoLicenseAudit'], [
            'at' => date('Y-m-d H:i:s'), 'actor' => $actor, 'action' => $action,
            'machineId' => $machineId, 'detail' => mb_substr($detail, 0, 120),
        ]);
        if (count($state['wxautoLicenseAudit']) > 100) {
            $state['wxautoLicenseAudit'] = array_slice($state['wxautoLicenseAudit'], 0, 100);
        }
    }

    private static function publicRow(array $row): array
    {
        return [
            'machineId' => $row['machineId'],
            'tokenPreview' => substr($row['licenseToken'], 0, 8) . '…(' . strlen($row['licenseToken']) . ' bytes)',
            'expiresAt' => $row['expiresAt'] ?? '', 'graceUntil' => $row['graceUntil'] ?? '',
            'keyId' => $row['keyId'] ?? '', 'label' => $row['label'] ?? '', 'updatedAt' => $row['updatedAt'],
        ];
    }

    /** Administrator surface: upload/list/remove vendor-issued licenses. */
    public function admin(string $token, string $method, string $relative, array $input, array $query): array
    {
        $state = $this->store->read();
        $actor = AdminAuthService::session($state, $token);
        if (!$actor) throw new AccountException('AUTH_REQUIRED', '管理员会话已失效', 401);
        if (!in_array('SUPER_ADMIN', $actor['roles'] ?? [], true)) {
            throw new AccountException('FORBIDDEN', '只有超级管理员可维护微信协议授权', 403);
        }
        $relative = trim($relative, '/');
        if ($method === 'POST' && $relative === '') {
            $entry = self::entry($input);
            $machineId = $entry['machineId'];
            $this->store->update(function (array $root) use ($entry, $machineId, $actor) {
                $root['wxautoLicenses'] ??= [];
                $root['wxautoLicenses'][$machineId] = $entry;
                self::audit($root, $actor['login'] ?? '', 'upsert', $machineId);
                return $root;
            });
            return ['item' => self::publicRow($entry)];
        }
        if ($method === 'GET' && $relative === '') {
            $rows = $state['wxautoLicenses'] ?? [];
            uasort($rows, fn($a, $b) => [$b['updatedAt'], $a['machineId']] <=> [$a['updatedAt'], $b['machineId']]);
            return ['items' => array_values(array_map([self::class, 'publicRow'], $rows))];
        }
        if ($method === 'DELETE' && $relative !== '') {
            $machineId = self::machineId($relative);
            $this->store->update(function (array $root) use ($machineId, $actor) {
                $root['wxautoLicenses'] ??= [];
                if (!isset($root['wxautoLicenses'][$machineId])) {
                    throw new AccountException('NOT_FOUND', '该机器授权不存在', 404);
                }
                unset($root['wxautoLicenses'][$machineId]);
                self::audit($root, $actor['login'] ?? '', 'delete', $machineId);
                return $root;
            });
            return ['deleted' => $machineId];
        }
        throw new AccountException('METHOD_NOT_ALLOWED', '请求方法不支持', 405);
    }

    /** Collection desktops fetch the license for their machine id. */
    public function issue(string $owner, mixed $machineId): array
    {
        $machineId = self::machineId($machineId);
        $state = $this->store->read();
        $row = $state['wxautoLicenses'][$machineId] ?? null;
        if (!is_array($row)) {
            throw new AccountException('WXAUTO_LICENSE_MISSING', '该设备尚未配置微信协议授权，请联系管理员上传', 404);
        }
        try {
            $this->store->update(function (array $root) use ($owner, $machineId) {
                self::audit($root, $owner, 'fetch', $machineId);
                return $root;
            });
        } catch (\Throwable) { /* issuance must not fail on audit lock contention */ }
        return [
            'machineId' => $row['machineId'], 'licenseToken' => $row['licenseToken'],
            'expiresAt' => $row['expiresAt'] ?? '', 'graceUntil' => $row['graceUntil'] ?? '',
            'keyId' => $row['keyId'] ?? '',
        ];
    }
}
