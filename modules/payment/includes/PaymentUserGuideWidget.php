<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentUserGuideRegistry.php';

/**
 * Reusable presentation helpers for the Hybrid Per-Portal User Guide:
 * - Page header '? User Guide' pill button
 * - Accessible Slide-Over Help Drawer ('This Page' + 'Portal Workflow')
 * - Role auto-detection for shared pages (Manager Read-Only vs. Officer Action)
 */

if (!function_exists('paymentUserGuideRegisterAssets')) {
    function paymentUserGuideRegisterAssets(): void
    {
        global $extraHeadCss;
        if (!isset($extraHeadCss) || !is_array($extraHeadCss)) {
            $extraHeadCss = [];
        }
        $cssUrl = rtrim(BASE_URL, '/') . '/modules/payment/assets/css/payment-user-guide.css?v=1';
        if (!in_array($cssUrl, $extraHeadCss, true)) {
            $extraHeadCss[] = $cssUrl;
        }
    }
}

if (!function_exists('paymentUserGuideResolvePortalKey')) {
    /**
     * Resolves the active staff portal key from the current authenticated role.
     * Ensures shared screens (Payment Concerns, Payment History, Bank Reconciliation)
     * automatically show the right instructions for Manager vs. Officer vs. Cashier.
     */
    function paymentUserGuideResolvePortalKey(?string $preferred = null): string
    {
        $valid = PaymentUserGuideRegistry::portalKeys();
        $roleKey = function_exists('getCurrentUserRoleKey') ? (string) getCurrentUserRoleKey() : '';
        if (in_array($roleKey, $valid, true)) {
            return $roleKey;
        }
        if (function_exists('paymentEffectivePermission') && $roleKey !== '') {
            if (paymentEffectivePermission($roleKey, 'billing.bulk.approve')) {
                return 'accounting_manager';
            }
            if (paymentEffectivePermission($roleKey, 'report.admin_dashboard.view')) {
                return 'accounting_admin';
            }
            if (paymentEffectivePermission($roleKey, 'billing.individual.process')) {
                return 'accounting_officer';
            }
            if (paymentEffectivePermission($roleKey, 'payment.cashier_dashboard')) {
                return 'cashier';
            }
        }
        if ($preferred !== null && in_array($preferred, $valid, true)) {
            return $preferred;
        }
        return 'accounting_officer';
    }
}

if (!function_exists('paymentUserGuideFullManualUrl')) {
    function paymentUserGuideFullManualUrl(string $portalKey, ?string $sectionKey = null): string
    {
        $query = ['portal' => $portalKey];
        if ($sectionKey !== null && $sectionKey !== '') {
            $query['section'] = $sectionKey;
        }
        return rtrim(BASE_URL, '/') . '/modules/payment/pages/shared/user-guide.php?' . http_build_query($query);
    }
}

if (!function_exists('paymentUserGuideButton')) {
    function paymentUserGuideButton(string $portalKey, string $pageKey, string $extraClass = ''): void
    {
        $portal = PaymentUserGuideRegistry::getPortal($portalKey);
        $page = PaymentUserGuideRegistry::getPage($portalKey, $pageKey);
        if ($portal === null || $page === null) {
            return;
        }
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $classes = trim('btn btn-sm pms-guide-trigger pms-no-print ' . $extraClass);
        echo '<button type="button" class="' . $e($classes) . '" data-pms-guide-open="pmsUserGuideDrawer" aria-controls="pmsUserGuideDrawer" aria-expanded="false" title="Open step-by-step guide for ' . $e((string) $page['title']) . '">';
        echo '<i class="ti ti-book-2" aria-hidden="true"></i><span>User Guide</span>';
        echo '</button>';
    }
}

if (!function_exists('paymentUserGuideDrawer')) {
    function paymentUserGuideDrawer(string $portalKey, string $pageKey): void
    {
        static $rendered = false;
        if ($rendered) {
            return;
        }

        $portal = PaymentUserGuideRegistry::getPortal($portalKey);
        $page = PaymentUserGuideRegistry::getPage($portalKey, $pageKey);
        if ($portal === null || $page === null) {
            return;
        }

        $rendered = true;
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $fullManualUrl = paymentUserGuideFullManualUrl($portalKey, $pageKey);
        $jsUrl = rtrim(BASE_URL, '/') . '/modules/payment/assets/js/payment-user-guide.js?v=1';
        $baseUrl = rtrim(BASE_URL, '/');
        ?>
<div class="pms-guide-backdrop pms-no-print" id="pmsUserGuideBackdrop" hidden></div>
<aside class="pms-guide-drawer pms-no-print"
       id="pmsUserGuideDrawer"
       role="dialog"
       aria-modal="true"
       aria-labelledby="pmsGuideDrawerTitle"
       data-portal-key="<?= $e($portalKey) ?>"
       data-page-key="<?= $e($pageKey) ?>"
       hidden>
    <div class="pms-guide-drawer__header">
        <div class="pms-guide-drawer__heading">
            <div class="pms-guide-drawer__badges">
                <span class="pms-guide-badge pms-guide-badge--portal">
                    <i class="ti ti-book-2" aria-hidden="true"></i>
                    <?= $e((string) $portal['role_badge']) ?> Guide
                </span>
                <span class="pms-guide-badge pms-guide-badge--mode"><?= $e((string) $page['access_mode']) ?></span>
            </div>
            <h2 id="pmsGuideDrawerTitle" class="pms-guide-drawer__title"><?= $e((string) $page['title']) ?></h2>
            <p class="pms-guide-drawer__subtitle"><?= $e((string) $page['subtitle']) ?></p>
        </div>
        <button type="button" class="pms-guide-close" data-pms-guide-close aria-label="Close User Guide">
            <i class="ti ti-x" aria-hidden="true"></i>
        </button>
    </div>

    <div class="pms-guide-tabs" role="tablist" aria-label="Guide view switcher">
        <button type="button"
                class="pms-guide-tab is-active"
                role="tab"
                id="pmsGuideTabPage"
                aria-selected="true"
                aria-controls="pmsGuidePanelPage"
                data-pms-guide-tab="page">
            <i class="ti ti-file-description" aria-hidden="true"></i>
            <span>This Page</span>
        </button>
        <button type="button"
                class="pms-guide-tab"
                role="tab"
                id="pmsGuideTabWorkflow"
                aria-selected="false"
                aria-controls="pmsGuidePanelWorkflow"
                data-pms-guide-tab="workflow">
            <i class="ti ti-list-numbers" aria-hidden="true"></i>
            <span>Portal Workflow</span>
        </button>
    </div>

    <div class="pms-guide-drawer__body">
        <!-- Tab 1: Current Page Guide -->
        <div id="pmsGuidePanelPage" role="tabpanel" aria-labelledby="pmsGuideTabPage" data-pms-guide-panel="page">
            <div class="pms-guide-callout pms-guide-callout--info">
                <div class="pms-guide-callout__title"><i class="ti ti-info-circle" aria-hidden="true"></i> What this page is for</div>
                <p class="mb-1"><?= $e((string) $page['purpose']) ?></p>
                <p class="mb-0 text-muted small"><strong>When to use:</strong> <?= $e((string) $page['when_to_use']) ?></p>
            </div>

            <section class="pms-guide-section">
                <h3 class="pms-guide-section__title"><i class="ti ti-checklist" aria-hidden="true"></i> Step-by-Step Instructions</h3>
                <ol class="pms-guide-steps">
                    <?php foreach ((array) $page['steps'] as $idx => $step): ?>
                        <li class="pms-guide-step">
                            <span class="pms-guide-step__num"><?= (int) $idx + 1 ?></span>
                            <div class="pms-guide-step__content">
                                <div class="pms-guide-step__title"><?= $e((string) ($step['title'] ?? '')) ?></div>
                                <p class="pms-guide-step__detail"><?= $e((string) ($step['detail'] ?? '')) ?></p>
                                <?php
                                $reqFields = (array) ($step['required_fields'] ?? []);
                                $optFields = (array) ($step['optional_fields'] ?? []);
                                if ($reqFields !== [] || $optFields !== []):
                                ?>
                                    <div class="pms-guide-fields">
                                        <?php foreach ($reqFields as $rf): ?>
                                            <span class="pms-guide-field-pill pms-guide-field-pill--req">Required: <?= $e((string) $rf) ?></span>
                                        <?php endforeach; ?>
                                        <?php foreach ($optFields as $of): ?>
                                            <span class="pms-guide-field-pill pms-guide-field-pill--opt">Optional: <?= $e((string) $of) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </section>

            <?php if (!empty($page['statuses_and_buttons'])): ?>
                <section class="pms-guide-section">
                    <h3 class="pms-guide-section__title"><i class="ti ti-tags" aria-hidden="true"></i> Buttons &amp; Status Meanings</h3>
                    <dl class="pms-guide-legend">
                        <?php foreach ((array) $page['statuses_and_buttons'] as $item): ?>
                            <div class="pms-guide-legend__row">
                                <dt><?= $e((string) ($item['label'] ?? '')) ?></dt>
                                <dd><?= $e((string) ($item['meaning'] ?? '')) ?></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                </section>
            <?php endif; ?>

            <?php if (!empty($page['common_mistakes'])): ?>
                <section class="pms-guide-section">
                    <h3 class="pms-guide-section__title"><i class="ti ti-alert-triangle" aria-hidden="true"></i> Common Issues &amp; Quick Fixes</h3>
                    <div class="pms-guide-tips">
                        <?php foreach ((array) $page['common_mistakes'] as $tip): ?>
                            <div class="pms-guide-tip">
                                <div class="pms-guide-tip__issue"><?= $e((string) ($tip['issue'] ?? '')) ?></div>
                                <div class="pms-guide-tip__fix"><strong>Fix:</strong> <?= $e((string) ($tip['fix'] ?? '')) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if (!empty($page['handoff'])): ?>
                <div class="pms-guide-callout pms-guide-callout--handoff">
                    <div class="pms-guide-callout__title"><i class="ti ti-arrow-forward-up" aria-hidden="true"></i> What happens next?</div>
                    <p class="mb-0"><?= $e((string) $page['handoff']) ?></p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Tab 2: Full Portal Process Order -->
        <div id="pmsGuidePanelWorkflow" role="tabpanel" aria-labelledby="pmsGuideTabWorkflow" data-pms-guide-panel="workflow" hidden>
            <div class="pms-guide-callout pms-guide-callout--info">
                <div class="pms-guide-callout__title"><i class="ti ti-compass" aria-hidden="true"></i> <?= $e((string) $portal['portal_name']) ?></div>
                <p class="mb-0"><?= $e((string) $portal['tagline']) ?></p>
            </div>

            <section class="pms-guide-section">
                <h3 class="pms-guide-section__title"><i class="ti ti-route" aria-hidden="true"></i> Recommended Order of Work</h3>
                <ol class="pms-guide-workflow-list">
                    <?php foreach ((array) $portal['workflow_order'] as $wf):
                        $wfPageKey = (string) ($wf['page_key'] ?? '');
                        $wfPage = $portal['pages'][$wfPageKey] ?? null;
                        $wfUrl = $wfPage !== null ? ($baseUrl . (string) $wfPage['url']) : '';
                        $isCurrent = $wfPageKey === $pageKey;
                    ?>
                        <li class="pms-guide-workflow-item <?= $isCurrent ? 'is-current' : '' ?>">
                            <span class="pms-guide-step__num"><?= (int) ($wf['step'] ?? 0) ?></span>
                            <div class="pms-guide-workflow-item__body">
                                <div class="pms-guide-workflow-item__title">
                                    <?= $e((string) ($wf['title'] ?? '')) ?>
                                    <?php if ($isCurrent): ?>
                                        <span class="pms-guide-current-pill">You are here</span>
                                    <?php endif; ?>
                                </div>
                                <p class="pms-guide-workflow-item__summary"><?= $e((string) ($wf['summary'] ?? '')) ?></p>
                                <?php if ($wfUrl !== '' && !$isCurrent): ?>
                                    <a class="pms-guide-inline-link" href="<?= $e($wfUrl) ?>">
                                        Open page <i class="ti ti-arrow-right" aria-hidden="true"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </section>
        </div>
    </div>

    <div class="pms-guide-drawer__footer">
        <a class="btn btn-primary btn-sm pms-guide-full-btn" href="<?= $e($fullManualUrl) ?>">
            <i class="ti ti-printer" aria-hidden="true"></i>
            <span>Open Full Manual &amp; Print</span>
        </a>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-pms-guide-close>
            <i class="ti ti-x" aria-hidden="true"></i>
            <span>Close</span>
        </button>
    </div>
</aside>
<script src="<?= $e($jsUrl) ?>" defer></script>
        <?php
    }
}
