<?php
/**
 * Copyright (C) 2026  Suhaib Siddiqi
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Role- and membership-based content gating (2.2.0).
 *
 * A rule can be set on a video, on a category (a category is the library's
 * playlist / collection) and as the site default. The most specific rule
 * that is not "inherit" wins: video → category → site default.
 *
 * Rule shape (stored as JSON in videos.access_rules, and per category slug
 * in the vidcellar_category_rules option):
 *
 *   mode        inherit | public | logged_in | restricted
 *   roles       WordPress role slugs                (restricted)
 *   wcm         WooCommerce Memberships plan IDs    (restricted)
 *   mepr        MemberPress membership IDs          (restricted)
 *   rcp         Restrict Content Pro level IDs      (restricted)
 *   pmpro       Paid Memberships Pro level IDs      (restricted)
 *   message     optional paywall text for this rule
 *   upgrade_url optional "Upgrade" link for this rule
 *
 * "restricted" lets a viewer in when ANY selected role OR ANY selected
 * active membership matches. Administrators bypass every rule unless the
 * site owner turns that off. Developers can extend matching with the
 * `vidcellar_access_user_matches` filter and override the final decision
 * with `vidcellar_access_decision`.
 */
class VidCellar_Access
{
    public const CATEGORY_OPTION = 'vidcellar_category_rules';
    public const MODES = ['inherit', 'public', 'logged_in', 'restricted'];

    /** @var array<string,array> per-request decision cache */
    private static $cache = [];

    // ------------------------------------------------------------------
    // Rules
    // ------------------------------------------------------------------

    public static function empty_rule(string $mode = 'inherit'): array
    {
        return ['mode' => $mode, 'roles' => [], 'wcm' => [], 'mepr' => [], 'rcp' => [], 'pmpro' => [], 'message' => '', 'upgrade_url' => ''];
    }

    public static function sanitize_rule($in, bool $allowInherit = true): array
    {
        $in = is_array($in) ? $in : [];
        $mode = in_array($in['mode'] ?? '', self::MODES, true) ? (string) $in['mode'] : ($allowInherit ? 'inherit' : 'public');
        if (! $allowInherit && 'inherit' === $mode) {
            $mode = 'public';
        }
        $ids = static function ($list) {
            return array_values(array_unique(array_filter(array_map('absint', (array) $list))));
        };
        $roles = array_values(array_intersect(array_keys(self::roles()), array_map('sanitize_key', (array) ($in['roles'] ?? []))));
        return [
            'mode'        => $mode,
            'roles'       => $roles,
            'wcm'         => $ids($in['wcm'] ?? []),
            'mepr'        => $ids($in['mepr'] ?? []),
            'rcp'         => $ids($in['rcp'] ?? []),
            'pmpro'       => $ids($in['pmpro'] ?? []),
            'message'     => substr(sanitize_textarea_field((string) ($in['message'] ?? '')), 0, 400),
            'upgrade_url' => esc_url_raw((string) ($in['upgrade_url'] ?? '')),
        ];
    }

    public static function video_rule(array $video): array
    {
        $raw = (string) ($video['access_rules'] ?? '');
        $rule = '' !== $raw ? json_decode($raw, true) : null;
        return self::sanitize_rule(is_array($rule) ? $rule : [], true);
    }

    public static function save_video_rule(int $videoId, $rule): void
    {
        $rule = self::sanitize_rule($rule, true);
        vidcellar_update_video($videoId, ['access_rules' => 'inherit' === $rule['mode'] ? '' : wp_json_encode($rule)]);
        self::$cache = [];
    }

    public static function category_rules(): array
    {
        $rules = get_option(self::CATEGORY_OPTION, []);
        return is_array($rules) ? $rules : [];
    }

    public static function category_rule(string $category): array
    {
        $slug = vidcellar_normalize_video_category($category);
        $rules = self::category_rules();
        return self::sanitize_rule($rules[$slug] ?? [], true);
    }

    public static function save_category_rule(string $category, $rule): void
    {
        $slug = vidcellar_normalize_video_category($category);
        if ('' === $slug) {
            return;
        }
        $rules = self::category_rules();
        $rule = self::sanitize_rule($rule, true);
        if ('inherit' === $rule['mode']) {
            unset($rules[$slug]);
        } else {
            $rules[$slug] = $rule;
        }
        update_option(self::CATEGORY_OPTION, $rules, false);
        self::$cache = [];
    }

    /** Move/delete a category's rule when the category is renamed or deleted. */
    public static function move_category_rule(string $fromSlug, string $toSlug): void
    {
        $rules = self::category_rules();
        if (! isset($rules[$fromSlug])) {
            return;
        }
        if ('' !== $toSlug) {
            $rules[$toSlug] = $rules[$fromSlug];
        }
        unset($rules[$fromSlug]);
        update_option(self::CATEGORY_OPTION, $rules, false);
    }

    /**
     * The rule that applies to a video, and where it came from.
     *
     * @return array{rule:array,source:string}
     */
    public static function effective_rule(array $video): array
    {
        $rule = self::video_rule($video);
        if ('inherit' !== $rule['mode']) {
            return ['rule' => $rule, 'source' => 'video'];
        }
        $rule = self::category_rule((string) ($video['category'] ?? ''));
        if ('inherit' !== $rule['mode']) {
            return ['rule' => $rule, 'source' => 'category'];
        }
        $default = (string) VidCellar_Security::get('default_access');
        return ['rule' => self::sanitize_rule(['mode' => 'logged_in' === $default ? 'logged_in' : 'public'], false), 'source' => 'default'];
    }

    /** True when the video is not public (used for "watermark protected videos"). */
    public static function is_protected(array $video): bool
    {
        return 'public' !== self::effective_rule($video)['rule']['mode'];
    }

    // ------------------------------------------------------------------
    // Decision
    // ------------------------------------------------------------------

    /**
     * May $userId watch $video?
     *
     * @return array{allowed:bool,reason:string,rule:array,source:string}
     *         reason: '' | login | role | membership
     */
    public static function can_view(array $video, int $userId): array
    {
        $key = (int) ($video['id'] ?? 0) . ':' . $userId;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $eff = self::effective_rule($video);
        $rule = $eff['rule'];
        $decision = ['allowed' => true, 'reason' => '', 'rule' => $rule, 'source' => $eff['source']];

        if ($userId > 0 && VidCellar_Security::get('admin_bypass') && user_can($userId, 'manage_options')) {
            $decision['reason'] = 'admin';
        } elseif ('logged_in' === $rule['mode']) {
            if ($userId < 1) {
                $decision = ['allowed' => false, 'reason' => 'login'] + $decision;
            }
        } elseif ('restricted' === $rule['mode']) {
            if ($userId < 1) {
                $decision = ['allowed' => false, 'reason' => 'login'] + $decision;
            } elseif (! self::user_matches($rule, $userId, $video)) {
                $decision = ['allowed' => false, 'reason' => self::has_memberships($rule) ? 'membership' : 'role'] + $decision;
            }
        }

        /**
         * Final say on a viewing decision.
         *
         * @param array $decision {allowed, reason, rule, source}
         * @param array $video    Video row.
         * @param int   $userId   Viewer (0 = guest).
         */
        $decision = (array) apply_filters('vidcellar_access_decision', $decision, $video, $userId);
        return self::$cache[$key] = $decision;
    }

    private static function has_memberships(array $rule): bool
    {
        return (bool) ($rule['wcm'] || $rule['mepr'] || $rule['rcp'] || $rule['pmpro']);
    }

    public static function user_matches(array $rule, int $userId, array $video = []): bool
    {
        $user = get_userdata($userId);
        if (! $user) {
            return false;
        }
        $match = false;
        if ($rule['roles'] && array_intersect($rule['roles'], (array) $user->roles)) {
            $match = true;
        }
        if (! $match && $rule['wcm'] && function_exists('wc_memberships_is_user_active_member')) {
            foreach ($rule['wcm'] as $planId) {
                if (wc_memberships_is_user_active_member($userId, (int) $planId)) {
                    $match = true;
                    break;
                }
            }
        }
        if (! $match && $rule['mepr'] && class_exists('MeprUser')) {
            $mepr = new MeprUser($userId);
            $active = method_exists($mepr, 'active_product_subscriptions') ? array_map('intval', (array) $mepr->active_product_subscriptions('ids')) : [];
            if (array_intersect($rule['mepr'], $active)) {
                $match = true;
            }
        }
        if (! $match && $rule['rcp']) {
            $match = self::rcp_matches($userId, $rule['rcp']);
        }
        if (! $match && $rule['pmpro'] && function_exists('pmpro_hasMembershipLevel')) {
            $match = (bool) pmpro_hasMembershipLevel(array_map('intval', $rule['pmpro']), $userId);
        }
        /**
         * Let other membership systems grant access to a restricted video.
         *
         * @param bool  $match  Whether a selected role or membership matched.
         * @param array $rule   The rule being evaluated.
         * @param int   $userId Viewer.
         * @param array $video  Video row (may be empty).
         */
        return (bool) apply_filters('vidcellar_access_user_matches', $match, $rule, $userId, $video);
    }

    private static function rcp_matches(int $userId, array $levels): bool
    {
        if (function_exists('rcp_get_customer_by_user_id')) {
            $customer = rcp_get_customer_by_user_id($userId);
            if ($customer && method_exists($customer, 'get_memberships')) {
                foreach ((array) $customer->get_memberships(['status' => ['active', 'cancelled']]) as $membership) {
                    if (! is_object($membership) || ! method_exists($membership, 'get_object_id')) {
                        continue;
                    }
                    $active = method_exists($membership, 'is_active') ? $membership->is_active() : true;
                    if ($active && in_array((int) $membership->get_object_id(), $levels, true)) {
                        return true;
                    }
                }
            }
            return false;
        }
        // Restrict Content Pro 2.x
        if (function_exists('rcp_get_subscription_id') && function_exists('rcp_is_active')) {
            return rcp_is_active($userId) && in_array((int) rcp_get_subscription_id($userId), $levels, true);
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Options for the admin UI
    // ------------------------------------------------------------------

    public static function roles(): array
    {
        if (! function_exists('wp_roles')) {
            return [];
        }
        $out = [];
        foreach (wp_roles()->get_names() as $slug => $name) {
            $out[$slug] = translate_user_role($name);
        }
        return $out;
    }

    /**
     * Membership plugins that are active, with their plans/levels.
     *
     * @return array<string,array{label:string,plans:array<int,string>}>
     */
    public static function providers(): array
    {
        $providers = [];
        if (function_exists('wc_memberships_get_membership_plans')) {
            $plans = [];
            foreach ((array) wc_memberships_get_membership_plans() as $plan) {
                if (is_object($plan) && method_exists($plan, 'get_id')) {
                    $plans[(int) $plan->get_id()] = (string) $plan->get_name();
                }
            }
            $providers['wcm'] = ['label' => 'WooCommerce Memberships', 'plans' => $plans];
        }
        if (class_exists('MeprUser') || post_type_exists('memberpressproduct')) {
            $plans = [];
            foreach (get_posts(['post_type' => 'memberpressproduct', 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC']) as $post) {
                $plans[(int) $post->ID] = (string) $post->post_title;
            }
            $providers['mepr'] = ['label' => 'MemberPress', 'plans' => $plans];
        }
        if (function_exists('rcp_get_membership_levels') || function_exists('rcp_get_subscription_levels')) {
            $plans = [];
            if (function_exists('rcp_get_membership_levels')) {
                foreach ((array) rcp_get_membership_levels(['number' => 200]) as $level) {
                    if (is_object($level) && method_exists($level, 'get_id')) {
                        $plans[(int) $level->get_id()] = (string) $level->get_name();
                    }
                }
            } else {
                foreach ((array) rcp_get_subscription_levels('all') as $level) {
                    if (is_object($level) && isset($level->id)) {
                        $plans[(int) $level->id] = (string) $level->name;
                    }
                }
            }
            $providers['rcp'] = ['label' => 'Restrict Content Pro', 'plans' => $plans];
        }
        if (function_exists('pmpro_getAllLevels')) {
            $plans = [];
            foreach ((array) pmpro_getAllLevels(true, true) as $level) {
                if (is_object($level) && isset($level->id)) {
                    $plans[(int) $level->id] = (string) $level->name;
                }
            }
            $providers['pmpro'] = ['label' => 'Paid Memberships Pro', 'plans' => $plans];
        }
        return (array) apply_filters('vidcellar_membership_providers', $providers);
    }

    /** One-line description of a rule for admin tables. */
    public static function describe(array $rule, string $source = ''): string
    {
        switch ($rule['mode']) {
            case 'inherit':
                return 'Inherit';
            case 'public':
                return 'Public';
            case 'logged_in':
                return 'Logged-in users';
            case 'restricted':
                $parts = [];
                $roles = self::roles();
                foreach ($rule['roles'] as $r) {
                    $parts[] = $roles[$r] ?? $r;
                }
                $providers = self::providers();
                foreach (['wcm', 'mepr', 'rcp', 'pmpro'] as $p) {
                    foreach ($rule[$p] as $id) {
                        $parts[] = $providers[$p]['plans'][$id] ?? ('#' . $id);
                    }
                }
                return 'Restricted: ' . ($parts ? implode(', ', $parts) : 'nobody (no role or plan selected)');
        }
        return '';
    }

    /**
     * Admin form fields for a rule. $name is the POST array name, e.g.
     * "vc_access" → vc_access[mode], vc_access[roles][] …
     */
    public static function rule_fields(string $name, array $rule, bool $allowInherit, string $inheritLabel = 'Inherit'): string
    {
        $id = 'vcacc-' . substr(md5($name . wp_rand()), 0, 8);
        $modes = [];
        if ($allowInherit) {
            $modes['inherit'] = $inheritLabel;
        }
        $modes += ['public' => 'Public — anyone can watch', 'logged_in' => 'Logged-in users only', 'restricted' => 'Only selected roles / membership plans'];

        $html = '<div class="vc-access-box" data-vc-access>';
        foreach ($modes as $value => $label) {
            $html .= '<label class="vc-access-mode"><input type="radio" name="' . esc_attr($name) . '[mode]" value="' . esc_attr($value) . '" ' . checked($rule['mode'], $value, false) . '> ' . esc_html($label) . '</label>';
        }
        $html .= '<div class="vc-access-sub" data-vc-access-sub>';
        $html .= '<div data-vc-access-who>';
        $html .= '<p style="margin:6px 0 2px;"><strong>Roles</strong></p><div class="vc-sec-grid">';
        foreach (self::roles() as $slug => $label) {
            $html .= '<label><input type="checkbox" name="' . esc_attr($name) . '[roles][]" value="' . esc_attr($slug) . '" ' . checked(in_array($slug, $rule['roles'], true), true, false) . '> ' . esc_html($label) . '</label>';
        }
        $html .= '</div>';
        $providers = self::providers();
        foreach ($providers as $key => $provider) {
            $html .= '<p style="margin:10px 0 2px;"><strong>' . esc_html($provider['label']) . '</strong></p>';
            if (! $provider['plans']) {
                $html .= '<p class="description">No plans found.</p>';
                continue;
            }
            $html .= '<div class="vc-sec-grid">';
            foreach ($provider['plans'] as $planId => $planName) {
                $html .= '<label><input type="checkbox" name="' . esc_attr($name) . '[' . esc_attr($key) . '][]" value="' . (int) $planId . '" ' . checked(in_array((int) $planId, $rule[$key] ?? [], true), true, false) . '> ' . esc_html($planName) . '</label>';
            }
            $html .= '</div>';
        }
        if (! $providers) {
            $html .= '<p class="description" style="margin-top:8px;">Membership plans appear here automatically when WooCommerce Memberships, MemberPress, Restrict Content Pro or Paid Memberships Pro is active.</p>';
        }
        $html .= '</div>';
        $html .= '<p style="margin:10px 0 2px;"><label for="' . esc_attr($id) . '-msg"><strong>Paywall message</strong> <span class="description">(optional — overrides the default)</span></label></p>';
        $html .= '<textarea id="' . esc_attr($id) . '-msg" name="' . esc_attr($name) . '[message]" rows="2" class="large-text">' . esc_textarea($rule['message']) . '</textarea>';
        $html .= '<p style="margin:6px 0 2px;"><label for="' . esc_attr($id) . '-url"><strong>Upgrade link</strong> <span class="description">(optional)</span></label></p>';
        $html .= '<input id="' . esc_attr($id) . '-url" type="url" name="' . esc_attr($name) . '[upgrade_url]" value="' . esc_attr($rule['upgrade_url']) . '" class="regular-text" placeholder="https://example.com/membership/">';
        $html .= '</div></div>';
        return $html;
    }

    /** Allowed HTML for rule_fields() when it is echoed through wp_kses(). */
    public static function kses_form(): array
    {
        $common = ['class' => true, 'style' => true, 'id' => true, 'data-vc-access' => true, 'data-vc-access-sub' => true, 'data-vc-access-who' => true, 'for' => true, 'hidden' => true];
        return [
            'div'      => $common,
            'p'        => $common,
            'span'     => $common,
            'strong'   => [],
            'label'    => $common,
            'input'    => $common + ['type' => true, 'name' => true, 'value' => true, 'checked' => true, 'placeholder' => true],
            'textarea' => $common + ['name' => true, 'rows' => true],
        ];
    }

    // ------------------------------------------------------------------
    // Paywall
    // ------------------------------------------------------------------

    /**
     * Data for the paywall card: used by the server-rendered card and by the
     * player when the session endpoint refuses playback after page load.
     */
    public static function paywall_data(array $video, array $decision): array
    {
        $s = VidCellar_Security::settings();
        $rule = $decision['rule'] ?? self::empty_rule();
        $loggedIn = is_user_logged_in();
        $reason = (string) ($decision['reason'] ?? 'login');
        $return = vidcellar_video_url((int) $video['id']);

        if ('' !== (string) ($rule['message'] ?? '')) {
            $message = (string) $rule['message'];
        } elseif ($loggedIn) {
            $message = (string) $s['paywall_message_denied'];
        } else {
            $message = (string) $s['paywall_message_login'];
        }
        if ('purchase' === $reason) {
            $message = 'Purchase this video to watch it.';
        }

        $actions = [];
        if (! $loggedIn) {
            $actions[] = ['label' => (string) $s['paywall_login_label'], 'url' => wp_login_url($return), 'primary' => true];
            if ($s['paywall_register'] && get_option('users_can_register')) {
                $actions[] = ['label' => 'Create account', 'url' => wp_registration_url(), 'primary' => false];
            }
        }
        if ('purchase' === $reason) {
            $actions[] = ['label' => 'Buy access', 'url' => $return, 'primary' => true];
        }
        $upgrade = (string) ($rule['upgrade_url'] ?? '') ?: (string) $s['paywall_upgrade_url'];
        // Guests on a "logged-in users" video only need to log in; members-
        // only videos also offer the upgrade path.
        if ('' !== $upgrade && ('login' !== $reason || 'restricted' === ($rule['mode'] ?? ''))) {
            $actions[] = ['label' => (string) $s['paywall_upgrade_label'], 'url' => $upgrade, 'primary' => $loggedIn];
        }

        $data = [
            'title'   => 'purchase' === $reason ? 'Rent or buy to watch' : (string) $s['paywall_title'],
            'message' => $message,
            'reason'  => $reason,
            'actions' => $actions,
            'poster'  => ! empty($video['thumbnail']) ? vidcellar_thumbnail_url((string) $video['thumbnail']) : '',
        ];
        /**
         * Filter the paywall card shown over a locked video.
         *
         * @param array $data     {title, message, reason, actions[{label,url,primary}], poster}
         * @param array $video    Video row.
         * @param array $decision Access decision.
         */
        return (array) apply_filters('vidcellar_paywall', $data, $video, $decision);
    }

    /**
     * Render the paywall card over a player-shaped frame. No stream URL,
     * token or player config is present in this markup.
     */
    public static function render_paywall(array $video, array $decision): string
    {
        if (function_exists('vidcellar_enqueue_player_assets')) {
            vidcellar_enqueue_player_assets();
        }
        $d = self::paywall_data($video, $decision);
        $titleId = 'vc-paywall-' . (int) $video['id'] . '-' . wp_rand(100, 999);
        ob_start(); ?>
        <div class="vcp-shell vcp-shell--locked">
            <div class="vcp-main">
                <div class="vcp-stage">
                    <div class="vc-paywall" style="aspect-ratio:16/9" data-reason="<?php echo esc_attr($d['reason']); ?>">
                        <?php if ('' !== $d['poster']) : ?>
                            <img class="vc-paywall__bg" src="<?php echo esc_url($d['poster']); ?>" alt="" width="1280" height="720" decoding="async" loading="lazy">
                        <?php endif; ?>
                        <div class="vc-paywall__scrim" aria-hidden="true"></div>
                        <div class="vc-paywall__card" role="group" aria-labelledby="<?php echo esc_attr($titleId); ?>">
                            <span class="vc-paywall__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" focusable="false"><path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 0 1 6 0v3H9zm3 4a2 2 0 0 1 1 3.73V19h-2v-1.27A2 2 0 0 1 12 14z"/></svg></span>
                            <h3 class="vc-paywall__title" id="<?php echo esc_attr($titleId); ?>"><?php echo esc_html($d['title']); ?></h3>
                            <p class="vc-paywall__message"><?php echo esc_html($d['message']); ?></p>
                            <?php if ($d['actions']) : ?>
                                <div class="vc-paywall__actions">
                                    <?php foreach ($d['actions'] as $a) : ?>
                                        <a class="vc-paywall__btn<?php echo ! empty($a['primary']) ? ' vc-paywall__btn--primary' : ''; ?>" href="<?php echo esc_url($a['url']); ?>"><?php echo esc_html($a['label']); ?></a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
        return (string) ob_get_clean();
    }
}
