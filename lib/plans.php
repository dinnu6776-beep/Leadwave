<?php
declare(strict_types=1);

/*
 * Plans and limits. Edit prices and limits here; the pricing page, the trial
 * signup and the in-app limits all read from this one list.
 * null = unlimited. Prices are per month in INR, excluding GST.
 * WhatsApp conversation charges are billed by Meta separately.
 */
const TRIAL_DAYS = 14;

function plans(): array
{
    return [
        'trial' => [
            'name' => 'Free trial', 'price' => 0, 'public' => false,
            'numbers' => 1, 'seats' => 2, 'landing_pages' => 2, 'contacts' => 1000,
        ],
        'internal' => [
            'name' => 'Internal', 'price' => 0, 'public' => false,
            'numbers' => null, 'seats' => null, 'landing_pages' => null, 'contacts' => null,
        ],
        'starter' => [
            'name' => 'Starter', 'price' => 999, 'public' => true,
            'tagline' => 'For a single business answering WhatsApp leads.',
            'numbers' => 1, 'seats' => 2, 'landing_pages' => 3, 'contacts' => 2000,
            'features' => ['Shared WhatsApp inbox', 'Lead pipeline', 'Message templates', 'Broadcasts to opted-in contacts', 'Free API setup'],
        ],
        'growth' => [
            'name' => 'Growth', 'price' => 2499, 'public' => true, 'popular' => true,
            'tagline' => 'For teams running Meta ads into WhatsApp.',
            'numbers' => 2, 'seats' => 5, 'landing_pages' => 10, 'contacts' => 10000,
            'features' => ['Everything in Starter', 'Click-to-WhatsApp ad tracking', 'Landing pages with Meta Pixel & GA4', 'Auto WhatsApp reply to form leads', 'CSV export'],
        ],
        'agency' => [
            'name' => 'Agency', 'price' => 5999, 'public' => true,
            'tagline' => 'For agencies managing many client numbers.',
            'numbers' => 5, 'seats' => 15, 'landing_pages' => null, 'contacts' => null,
            'features' => ['Everything in Growth', 'Up to 5 WhatsApp numbers', 'Unlimited landing pages', 'Unlimited contacts', 'Priority onboarding'],
        ],
    ];
}

function plan_of(?array $ws): array
{
    $p = plans();
    return $p[$ws['plan'] ?? 'starter'] ?? $p['starter'];
}

function plan_limit(?array $ws, string $key): ?int
{
    $v = plan_of($ws)[$key] ?? null;
    return $v === null ? null : (int)$v;
}

function fmt_limit(?int $n): string
{
    return $n === null ? 'Unlimited' : number_format($n);
}

/** Current count for a metered resource ('numbers' | 'seats' | 'contacts' | 'landing_pages') in a workspace. */
function ws_resource_count(int $wsId, string $key): int
{
    return match ($key) {
        'numbers' => (int)val('SELECT COUNT(*) FROM wa_accounts WHERE workspace_id = ?', [$wsId]),
        'seats' => (int)val("SELECT COUNT(*) FROM users WHERE workspace_id = ? AND role <> 'superadmin'", [$wsId]),
        'contacts' => (int)val('SELECT COUNT(*) FROM contacts WHERE workspace_id = ?', [$wsId]),
        'landing_pages' => (int)val('SELECT COUNT(*) FROM landing_pages WHERE workspace_id = ?', [$wsId]),
        default => 0,
    };
}

/** Remaining slots for a metered resource, or null if unlimited (or superadmin). */
function plan_remaining(?array $ws, string $key): ?int
{
    if (is_superadmin() || !$ws) return null;
    $lim = plan_limit($ws, $key);
    if ($lim === null) return null;
    return max(0, $lim - ws_resource_count((int)$ws['id'], $key));
}

/** Human-readable error if adding $adding items exceeds the workspace plan limit, or null if allowed. */
function plan_limit_error(?array $ws, string $key, int $adding = 1): ?string
{
    $rem = plan_remaining($ws, $key);
    if ($rem === null || $rem >= $adding) return null;
    $lim = plan_limit($ws, $key);
    $labels = ['numbers' => 'WhatsApp numbers', 'seats' => 'team logins', 'contacts' => 'contacts', 'landing_pages' => 'landing pages'];
    $label = $labels[$key] ?? $key;
    $planName = plan_of($ws)['name'] ?? 'current';
    return "Your $planName plan includes up to " . number_format((int)$lim) . " $label. Upgrade on Plan & billing to add more.";
}

/** Days left in the trial, or null if this workspace is not on a trial. */
function trial_days_left(?array $ws): ?int
{
    if (!$ws || ($ws['plan'] ?? '') !== 'trial' || empty($ws['trial_ends_at'])) return null;
    return (int)max(0, ceil((strtotime($ws['trial_ends_at']) - time()) / 86400));
}

function trial_expired(?array $ws): bool
{
    return $ws && ($ws['plan'] ?? '') === 'trial' && !empty($ws['trial_ends_at']) && strtotime($ws['trial_ends_at']) < time();
}

/** Business contact used across the site and for upgrades. */
function company(): array
{
    return [
        'legal' => 'QuickInsight Marketing Solutions Private Limited',
        'brand' => 'LeadWave',
        'city' => 'Manikonda, Hyderabad, Telangana, India',
        'email' => (string)cfg('support_email', 'quickinsightsolutions@gmail.com'),
        'phone' => (string)cfg('support_phone', '+91 90597 46776'),
        'wa' => preg_replace('/\D+/', '', (string)cfg('support_phone', '919059746776')),
    ];
}

function wa_link(string $text): string
{
    return 'https://wa.me/' . company()['wa'] . '?text=' . rawurlencode($text);
}
