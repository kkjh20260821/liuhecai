<?php
namespace app\support;

/**
 * Resolves the currently effective purchased feature snapshot from one root
 * state.  This class is deliberately pure: callers pass the state already
 * read (or held under the JsonStore root lock), so a purchase cannot race a
 * second hidden read.  The membership expiry on the identity is authoritative.
 */
final class MembershipEntitlements
{
    public const SCHEMA_VERSION = 1;
    private const LEGACY_IMPLICIT = ['ADMIN_REPLENISHMENT','FREQUENCY_RANK','SALESPERSON_VIEW'];

    private static function features(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益绑定无效',409);
        $out=[];
        foreach ($value as $feature) {
            if (!is_string($feature) || !in_array($feature, MembershipCatalog::FEATURES, true) || isset($out[$feature]))
                throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益绑定无效',409);
            $out[$feature]=true;
        }
        return array_keys($out);
    }

    private static function binding(array $state,array $identity): ?array
    {
        $id=$identity['activeMembershipBindingId']??$identity['membershipEntitlementBindingId']??null;
        if ($id===null || $id==='') return null;
        if (!is_string($id) && !is_int($id)) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益绑定引用无效',409);
        $bindings=$state['membershipBindings']??$state['membershipEntitlementBindings']??[];
        $row=null;
        if (is_array($bindings)) {
            if (array_is_list($bindings)) {
                foreach ($bindings as $candidate) if (is_array($candidate) && (string)($candidate['bindingId']??$candidate['id']??'')===(string)$id) {$row=$candidate;break;}
            } elseif (is_array($bindings[(string)$id]??null)) $row=$bindings[(string)$id];
        }
        if (!is_array($row) || (string)($row['accountId']??'')!==(string)$identity['id'])
            throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益绑定不存在或账号不匹配',409);
        if ((string)($row['bindingId']??'')!==(string)$id) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益绑定标识不匹配',409);
        if (($row['accountId']??null)!==$identity['id']) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益绑定账号不匹配',409);
        if (!isset($row['planSnapshotId']) || !is_string($row['planSnapshotId'])) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益快照引用缺失',409);
        $snapshots=$state['membershipPlanSnapshots']??[];$snapshot=null;
        if (is_array($snapshots)) {
            if (array_is_list($snapshots)) {
                foreach ($snapshots as $candidate) if (is_array($candidate) && (string)($candidate['snapshotId']??$candidate['id']??'')===$row['planSnapshotId']) {$snapshot=$candidate;break;}
            } elseif (is_array($snapshots[$row['planSnapshotId']]??null)) $snapshot=$snapshots[$row['planSnapshotId']];
        }
        $snapshot=$snapshot??$row['planSnapshot']??$row['snapshot']??null;
        if (!is_array($snapshot)) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益快照缺失',409);
        $permissions=self::features($snapshot['permissions']??$row['permissions']??null);
        if (!is_string($row['sourceType']??'USER_PURCHASE') || !in_array($row['sourceType'],['USER_PURCHASE','INVITE_REGISTRATION','ADMIN_MEMBERSHIP'],true) || !is_string($row['sourceId']??'') || $row['sourceId']==='')
            throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益成交来源不完整',409);
        if (!is_string($snapshot['catalogVersion']??$row['catalogVersion']??null) || ($snapshot['catalogVersion']??$row['catalogVersion']??'')==='' || !is_string($snapshot['planCode']??$row['planCode']??null) || ($snapshot['planCode']??$row['planCode']??'')==='')
            throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益成交快照不完整',409);
        if (!is_string($snapshot['contentHash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$snapshot['contentHash']))
            throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益快照摘要无效',409);
        $canonicalKeys=['planCode','planName','price','durationDays','active','sortOrder','rankingLimit','permissions','catalogVersion','planRevision','sourceMode','observedAt'];$canonical=[];
        foreach($canonicalKeys as $key){if(!array_key_exists($key,$snapshot))throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益快照字段缺失',409);$canonical[$key]=$snapshot[$key];}
        try {
            $fields=MembershipCatalog::fields(array_intersect_key($snapshot,array_flip(MembershipCatalog::FIELDS)));
            if($fields['planName']!==$snapshot['planName']||$fields['price']!==$snapshot['price']||$fields['permissions']!==$snapshot['permissions'])
                throw new \InvalidArgumentException('non-canonical plan snapshot');
            $expectedHash=hash('sha256',json_encode($canonical,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
            if(!hash_equals($expectedHash,$snapshot['contentHash']))throw new \InvalidArgumentException('plan snapshot content hash mismatch');
        } catch(AccountException $e){throw $e;} catch(\Throwable){throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益快照字段或摘要无效',409);}
        $effectiveAt=$row['effectiveAt']??$row['createdAt']??null;
        $effectiveTs=self::timestamp($effectiveAt);
        if ($effectiveTs===null) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员权益生效时间无效',409);
        return ['row'=>$row,'snapshot'=>$snapshot,'permissions'=>$permissions,'effectiveAt'=>$effectiveAt,'effectiveTs'=>$effectiveTs];
    }

    private static function timestamp(mixed $value): ?int
    {
        if (is_int($value)) return $value>0?$value:null;
        if (!is_string($value)||$value==='') return null;
        $time=strtotime($value); return $time===false?null:$time;
    }

    /** Resolve one account's feature snapshot from a root state. */
    public static function resolve(array $state,string $owner,?int $now=null): array
    {
        $identity=AccountDirectory::find($state,$owner);
        if (!$identity) throw new AccountException('ACCOUNT_NOT_FOUND','账号不存在',404);
        $now??=time();
        $expiresAt=$identity['expiresAt']??null;$expiry=self::timestamp($expiresAt);
        $expired=$expiry!==null&&$expiry<=$now;
        $binding=self::binding($state,$identity);
        $rawPermissions=$identity['permissions']??[];
        if(!is_array($rawPermissions)||!array_is_list($rawPermissions)||array_filter($rawPermissions,fn($permission)=>!is_string($permission)))
            throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','账号权限数据无效',409);
        $nonPlan=array_values(array_unique(array_filter($rawPermissions,fn($permission)=>!in_array($permission,MembershipCatalog::FEATURES,true))));
        if ($binding!==null) {
            $mode='BOUND';$features=$binding['permissions'];$legacy=[];$bindingId=(string)($binding['row']['bindingId']??$binding['row']['id']);$revision=$identity['membershipRevision']??$binding['row']['membershipRevision']??null;
            $rankingLimit=$binding['snapshot']['rankingLimit']??null;
            if ($rankingLimit!==null && (!is_int($rankingLimit)||$rankingLimit<0)) throw new AccountException('MEMBERSHIP_ENTITLEMENT_INVALID','会员查看额度快照无效',409);
        } else {
            $mode='LEGACY_IDENTITY';$features=self::features(array_values(array_filter($rawPermissions,fn($f)=>in_array($f,MembershipCatalog::FEATURES,true))));
            $legacy=array_values(array_diff(self::LEGACY_IMPLICIT,$features));$features=array_values(array_unique(array_merge($features,$legacy)));
            $bindingId=null;$revision=null;$rankingLimit=null;
        }
        $pending=$binding!==null&&$binding['effectiveTs']>$now;
        if($pending){$mode='BINDING_PENDING';$features=[];$legacy=[];}
        $permissions=array_values(array_unique(array_merge($nonPlan,$features)));
        return ['mode'=>$mode,'active'=>!$expired&&!$pending&&($mode==='BOUND'||$mode==='LEGACY_IDENTITY'),'expired'=>$expired,'expiresAt'=>$expiresAt,
            'bindingId'=>$bindingId,'entitlementRevision'=>$revision,'permissions'=>$permissions,'features'=>$features,
            'legacyImplicitFeatures'=>$legacy,'rankingLimit'=>$rankingLimit,'ownerId'=>$identity['id'],'resolvedAt'=>$now,
            'sourceScopeKnown'=>false];
    }

    public static function has(array $state,string $owner,string $feature,?int $now=null): bool
    {
        if (!in_array($feature,MembershipCatalog::FEATURES,true)) throw new \InvalidArgumentException('未知会员特性');
        $resolved=self::resolve($state,$owner,$now);return $resolved['active']&&in_array($feature,$resolved['permissions'],true);
    }

    public static function assertFeature(array $state,string $owner,string $feature,?int $now=null): void
    {
        if (!self::has($state,$owner,$feature,$now)) throw new AccountException('MEMBERSHIP_FEATURE_REQUIRED','当前套餐未启用该功能',403);
    }

    /** Resolve from an AccountStore projection already tied to a root snapshot. */
    public static function fromBusinessSnapshot(array $state): ?array
    {
        return is_array($state['_entitlements']??null)?$state['_entitlements']:null;
    }

    public static function assertSnapshotFeature(array $state,string $feature): void
    {
        if(!in_array($feature,MembershipCatalog::FEATURES,true))throw new \InvalidArgumentException('未知会员特性');
        $entitlement=self::fromBusinessSnapshot($state);
        if($entitlement===null){
            $owner=(string)($state['_account']['id']??$state['identity']['id']??AccountDirectory::primary($state)['id']);
            $entitlement=self::resolve($state,$owner);
        }
        if($entitlement!==null && (!$entitlement['active']||!in_array($feature,$entitlement['features'],true)))
            throw new AccountException('MEMBERSHIP_FEATURE_REQUIRED','当前套餐未启用该功能',403);
    }
}
