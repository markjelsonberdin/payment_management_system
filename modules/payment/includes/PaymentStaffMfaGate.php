<?php
declare(strict_types=1);

/**
 * Payment staff MFA policy, development rollout ONLY.
 * A trusted post-verification handler must stamp this server-side session.
 * A query parameter or an unverified OTP/passkey request must never stamp it.
 */
final class PaymentStaffMfaGate
{
    public const KEY = 'payment_staff_verified_factor';
    private const STAFF = ['mis_admin','accounting_admin','accounting_officer','cashier'];
    public static function enabled(array $env): bool
    {
        return ($env['APP_ENV'] ?? '') === 'development'
            && ($env['PAYMENT_STAFF_MFA_ENFORCEMENT'] ?? '') === '1'
            && ($env['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'] ?? '') === '1'
            && in_array(($env['REMOTE_ADDR'] ?? ''),['127.0.0.1','::1'],true);
    }
    public static function staff(array $session): bool
    {
        return in_array($session['user_role_key'] ?? null,self::STAFF,true);
    }
    public static function clear(array &$session): void
    {
        unset($session[self::KEY]);
    }
    public static function stamp(array &$session, string $factor, int $now): bool
    {
        self::clear($session);
        if (!in_array($factor,['totp','passkey'],true) || !self::staff($session)
            || !empty($session['pending_2fa']) || !empty($session['must_change_password'])) return false;
        $id=$session['user_id'] ?? null;
        $login=$session['login_at'] ?? null;
        $epoch=$session['user_kick_epoch'] ?? null;
        if (!is_int($id) || $id<1 || !is_int($login) || $login<1
            || !is_int($epoch) || $epoch<0 || $now<$login || $now-$login>=28800) return false;
        $session[self::KEY]=[
            'user_id'=>$id,'role'=>$session['user_role_key'],'login_at'=>$login,
            'kick_epoch'=>$epoch,'method'=>$factor,'verified_at'=>$now,
        ];
        return true;
    }
    public static function check(array $session, int $now, ?array $actor, ?int $currentEpoch): string
    {
        if (!self::staff($session)) return 'ROLE_NOT_ALLOWED';
        if (!empty($session['pending_2fa'])) return 'MFA_PENDING';
        if (!empty($session['must_change_password'])) return 'PASSWORD_CHANGE_REQUIRED';
        $proof=$session[self::KEY] ?? null;
        if (!is_array($proof) || !in_array($proof['method'] ?? null,['totp','passkey'],true))
            return 'MFA_REQUIRED';
        foreach (['user_id','role','login_at','kick_epoch'] as $field) {
            $sessionField=$field==='role'?'user_role_key':($field==='kick_epoch'?'user_kick_epoch':$field);
            if (!isset($session[$sessionField]) || $proof[$field] !== $session[$sessionField])
                return 'SESSION_PROOF_MISMATCH';
        }
        $login=$session['login_at'];
        $last=$session['last_activity'] ?? null;
        $verified=$proof['verified_at'] ?? null;
        if (!is_int($login) || !is_int($last) || !is_int($verified)
            || $login<=0 || $verified<$login || $verified>$now
            || $last<$login || $last>$now || $now-$last>=1800
            || $now-$login>=28800) return 'SESSION_EXPIRED';
        if (!$actor || (int)($actor['id']??0)!==$session['user_id']
            || ($actor['role_key']??null)!==$session['user_role_key']
            || ($actor['status']??null)!=='active') return 'ACTOR_STALE';
        if (!is_int($currentEpoch) || $currentEpoch<0 || $currentEpoch!==$session['user_kick_epoch'])
            return 'SESSION_REVOKED';
        return 'ALLOWED';
    }
}
