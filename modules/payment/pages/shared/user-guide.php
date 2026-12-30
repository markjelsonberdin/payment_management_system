<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';

requireAuth();

$validPortals = PaymentUserGuideRegistry::portalKeys();
$requestedPortal = trim((string) ($_GET['portal'] ?? ''));

if ($requestedPortal === '') {
    $roleKey = function_exists('getCurrentUserRoleKey') ? (string) getCurrentUserRoleKey() : '';
    if (!in_array($roleKey, $validPortals, true)) {
        if (function_exists('smsLogAccessDenied')) {
            smsLogAccessDenied('Portal User Guide');
        }
        http_response_code(403);
        exit('Portal User Guide is restricted to Payment Management staff portals.');
    }
    $portalKey = $roleKey;
} else {
    if (!in_array($requestedPortal, $validPortals, true)) {
        if (function_exists('smsLogAccessDenied')) {
            smsLogAccessDenied('Invalid Portal User Guide');
        }
        http_response_code(403);
        exit('Requested portal user guide is not available.');
    }
    $portalKey = $requestedPortal;
}

$portal = PaymentUserGuideRegistry::getPortal($portalKey);
if ($portal === null) {
    http_response_code(404);
    exit('Portal guide not found.');
}

// Strict canonical RBAC check — every staff portal manual is isolated to its own role.
requirePaymentPermission((string) $portal['required_permission']);

$requestedSection = trim((string) ($_GET['section'] ?? ''));
$pages = (array) ($portal['pages'] ?? []);
$initialSection = ($requestedSection !== '' && isset($pages[$requestedSection])) ? $requestedSection : '';

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$baseUrl = rtrim(BASE_URL, '/');
$portalHomeUrl = $baseUrl . (string) $portal['home_url'];

$pageTitle = (string) $portal['portal_name'] . ' — User Guide';
$activeModule = 'payment';
$activePage = 'shared/user-guide';
$extraHeadCss = [
    $baseUrl . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9',
];
paymentUserGuideRegisterAssets();

$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => $portalHomeUrl],
    ['label' => (string) $portal['role_badge'], 'url' => $portalHomeUrl],
    ['label' => 'User Guide', 'url' => null],
];

require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>

<main class="container-fluid payment-page pms-ui ap-dash py-4"
      id="pmsFullUserManual"
      data-portal-key="<?= $e($portalKey) ?>"
      data-initial-section="<?= $e($initialSection) ?>">

    <!-- Print-Only Institutional Header -->
    <div class="pms-manual-print-banner">
        <div style="font-size: 11px; font-weight: 700; color: #475569; letter-spacing: 0.04em; text-transform: uppercase;">
            Bestlink College of the Philippines, Inc. · Payment Management System
        </div>
        <h1 style="margin: 4px 0 2px; font-size: 20px; color: #1e3a8a;"><?= $e((string) $portal['portal_name']) ?> — Staff User Manual</h1>
        <p style="margin: 0; font-size: 12px; color: #334155;"><?= $e((string) $portal['tagline']) ?></p>
    </div>

    <!-- Header -->
    <header class="mgr-header pms-no-print">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-book-2" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1><?= $e((string) $portal['portal_name']) ?> Manual</h1>
                    <span class="mgr-code-pill"><?= $e((string) $portal['role_badge']) ?></span>
                </div>
                <p class="mgr-header__sub"><?= $e((string) $portal['tagline']) ?></p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <a href="<?= $e($portalHomeUrl) ?>" class="btn btn-outline-secondary btn-sm">
                <i class="ti ti-arrow-left" aria-hidden="true"></i><span>Back to Portal</span>
            </a>
            <button type="button" id="pmsManualPrintBtn" class="btn btn-primary btn-sm">
                <i class="ti ti-printer" aria-hidden="true"></i><span>Print / Save as PDF</span>
            </button>
        </div>
    </header>

    <!-- Search Bar -->
    <section class="pms-manual-search-bar pms-no-print" aria-label="Search manual">
        <div class="pms-manual-search-input-wrap">
            <i class="ti ti-search" aria-hidden="true"></i>
            <input type="search"
                   id="pmsManualSearchInput"
                   class="form-control form-control-sm"
                   placeholder="Search steps, buttons, statuses, or troubleshooting tips (e.g., refund, schedule, SOA, closing)..."
                   autocomplete="off">
        </div>
        <button type="button" id="pmsManualSearchClear" class="btn btn-outline-secondary btn-sm" hidden>
            <i class="ti ti-x" aria-hidden="true"></i><span>Clear</span>
        </button>
        <span id="pmsManualSearchCount" class="small text-muted fw-semibold"></span>
    </section>

    <div class="pms-manual-layout">
        <!-- Sticky Left Table of Contents -->
        <aside class="pms-manual-toc pms-no-print" aria-label="Manual Table of Contents">
            <h2 class="pms-manual-toc__title">Contents</h2>
            <ul class="pms-manual-toc__list">
                <li>
                    <a class="pms-manual-toc__link <?= $initialSection === '' ? 'is-active' : '' ?>"
                       href="#section-workflow"
                       data-toc-section="workflow">
                        <i class="ti ti-list-numbers" aria-hidden="true"></i>
                        <span>Recommended Process Order</span>
                    </a>
                </li>
                <?php foreach ($pages as $pKey => $pData): ?>
                    <li>
                        <a class="pms-manual-toc__link <?= $initialSection === $pKey ? 'is-active' : '' ?>"
                           href="#section-<?= $e((string) $pKey) ?>"
                           data-toc-section="<?= $e((string) $pKey) ?>">
                            <i class="ti ti-file-description" aria-hidden="true"></i>
                            <span><?= $e((string) $pData['title']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </aside>

        <!-- Main Manual Content -->
        <div>
            <!-- Quick Start Workflow Card -->
            <section id="section-workflow"
                     class="pms-manual-card"
                     data-manual-section="workflow"
                     data-search-text="<?= $e('recommended order of work process workflow ' . (string) $portal['portal_name'] . ' ' . (string) $portal['tagline']) ?>">
                <div class="pms-manual-card__header">
                    <div>
                        <h2 class="pms-manual-card__title"><i class="ti ti-route text-primary me-1" aria-hidden="true"></i> Recommended Order of Work</h2>
                        <p class="pms-manual-card__sub">Follow these steps in sequence so every screen has the data it expects.</p>
                    </div>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle">Quick Start</span>
                </div>

                <div class="pms-manual-workflow-grid">
                    <?php foreach ((array) ($portal['workflow_order'] ?? []) as $wf):
                        $wfPageKey = (string) ($wf['page_key'] ?? '');
                        $wfTarget = $pages[$wfPageKey] ?? null;
                    ?>
                        <div class="pms-guide-workflow-item">
                            <span class="pms-guide-step__num"><?= (int) ($wf['step'] ?? 0) ?></span>
                            <div class="pms-guide-workflow-item__body">
                                <div class="pms-guide-workflow-item__title"><?= $e((string) ($wf['title'] ?? '')) ?></div>
                                <p class="pms-guide-workflow-item__summary"><?= $e((string) ($wf['summary'] ?? '')) ?></p>
                                <?php if ($wfTarget !== null): ?>
                                    <a class="pms-guide-inline-link pms-no-print" href="#section-<?= $e($wfPageKey) ?>">
                                        Jump to guide <i class="ti ti-arrow-down" aria-hidden="true"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <!-- Per-Page Detailed Sections -->
            <?php foreach ($pages as $pKey => $pData):
                $searchBlobParts = [
                    (string) $pData['title'],
                    (string) $pData['subtitle'],
                    (string) $pData['access_mode'],
                    (string) $pData['purpose'],
                    (string) $pData['when_to_use'],
                    (string) ($pData['handoff'] ?? ''),
                ];
                foreach ((array) ($pData['steps'] ?? []) as $st) {
                    $searchBlobParts[] = (string) ($st['title'] ?? '');
                    $searchBlobParts[] = (string) ($st['detail'] ?? '');
                }
                foreach ((array) ($pData['statuses_and_buttons'] ?? []) as $sb) {
                    $searchBlobParts[] = (string) ($sb['label'] ?? '');
                    $searchBlobParts[] = (string) ($sb['meaning'] ?? '');
                }
                foreach ((array) ($pData['common_mistakes'] ?? []) as $cm) {
                    $searchBlobParts[] = (string) ($cm['issue'] ?? '');
                    $searchBlobParts[] = (string) ($cm['fix'] ?? '');
                }
                $pageDirectUrl = $baseUrl . (string) $pData['url'];
            ?>
                <article id="section-<?= $e((string) $pKey) ?>"
                         class="pms-manual-card"
                         data-manual-section="<?= $e((string) $pKey) ?>"
                         data-search-text="<?= $e(implode(' ', $searchBlobParts)) ?>">
                    <div class="pms-manual-card__header">
                        <div>
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                <h2 class="pms-manual-card__title"><?= $e((string) $pData['title']) ?></h2>
                                <span class="badge bg-light text-primary border"><?= $e((string) $pData['access_mode']) ?></span>
                            </div>
                            <p class="pms-manual-card__sub"><?= $e((string) $pData['subtitle']) ?></p>
                        </div>
                        <a href="<?= $e($pageDirectUrl) ?>" class="btn btn-outline-primary btn-sm pms-no-print">
                            <i class="ti ti-external-link" aria-hidden="true"></i><span>Open Screen</span>
                        </a>
                    </div>

                    <div class="pms-guide-callout pms-guide-callout--info mb-3">
                        <div class="pms-guide-callout__title"><i class="ti ti-info-circle" aria-hidden="true"></i> Purpose &amp; When to Use</div>
                        <p class="mb-1"><?= $e((string) $pData['purpose']) ?></p>
                        <p class="mb-0 text-muted small"><strong>When to use:</strong> <?= $e((string) $pData['when_to_use']) ?></p>
                    </div>

                    <div class="pms-guide-section">
                        <h3 class="pms-guide-section__title"><i class="ti ti-checklist" aria-hidden="true"></i> Step-by-Step Instructions</h3>
                        <ol class="pms-guide-steps">
                            <?php foreach ((array) ($pData['steps'] ?? []) as $idx => $step): ?>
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
                    </div>

                    <div class="row g-3 mt-1">
                        <?php if (!empty($pData['statuses_and_buttons'])): ?>
                            <div class="col-md-6">
                                <div class="pms-guide-section mt-2">
                                    <h3 class="pms-guide-section__title"><i class="ti ti-tags" aria-hidden="true"></i> Buttons &amp; Status Meanings</h3>
                                    <dl class="pms-guide-legend">
                                        <?php foreach ((array) $pData['statuses_and_buttons'] as $item): ?>
                                            <div class="pms-guide-legend__row">
                                                <dt><?= $e((string) ($item['label'] ?? '')) ?></dt>
                                                <dd><?= $e((string) ($item['meaning'] ?? '')) ?></dd>
                                            </div>
                                        <?php endforeach; ?>
                                    </dl>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($pData['common_mistakes'])): ?>
                            <div class="col-md-6">
                                <div class="pms-guide-section mt-2">
                                    <h3 class="pms-guide-section__title"><i class="ti ti-alert-triangle" aria-hidden="true"></i> Common Issues &amp; Quick Fixes</h3>
                                    <div class="pms-guide-tips">
                                        <?php foreach ((array) $pData['common_mistakes'] as $tip): ?>
                                            <div class="pms-guide-tip">
                                                <div class="pms-guide-tip__issue"><?= $e((string) ($tip['issue'] ?? '')) ?></div>
                                                <div class="pms-guide-tip__fix"><strong>Fix:</strong> <?= $e((string) ($tip['fix'] ?? '')) ?></div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($pData['handoff'])): ?>
                        <div class="pms-guide-callout pms-guide-callout--handoff mt-3">
                            <div class="pms-guide-callout__title"><i class="ti ti-arrow-forward-up" aria-hidden="true"></i> What happens next?</div>
                            <p class="mb-0"><?= $e((string) $pData['handoff']) ?></p>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>

            <div id="pmsManualEmptyState" class="pms-manual-card text-center py-5" hidden>
                <i class="ti ti-search-off text-muted" style="font-size: 2rem;" aria-hidden="true"></i>
                <h3 class="h6 fw-bold mt-2 mb-1">No matching guide sections</h3>
                <p class="text-muted small mb-0">Try a simpler keyword such as <strong>billing</strong>, <strong>receipt</strong>, <strong>refund</strong>, or <strong>schedule</strong>.</p>
            </div>
        </div>
    </div>
</main>

<script src="<?= $e($baseUrl . '/modules/payment/assets/js/payment-user-guide.js?v=1') ?>" defer></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
