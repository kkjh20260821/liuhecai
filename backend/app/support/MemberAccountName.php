<?php
namespace app\support;

/** Login-name shape shared by admin member creation. Distinct from the cc…@qq.com invite format. */
final class MemberAccountName
{
    public static function normalize(mixed $value): string
    {
        if (!is_string($value)) throw new \InvalidArgumentException('登录账号格式无效');
        $value = strtolower(trim($value));
        if (strlen($value)>128 || !filter_var($value,FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('请输入有效的邮箱账号，最多 128 字符');
        }
        return $value;
    }
}
