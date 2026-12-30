<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
if (smsNormalizeRoleKey(getCurrentUserRoleKey()) !== 'accounting_admin') {
    smsLogAccessDenied('Fee policy');
    http_response_code(403);
    exit('This workflow is restricted to Accounting Admin.');
}
requirePaymentPermission('fee.manage');
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentFeePolicyService.php';

$corePdo = db();
$service = new PaymentFeePolicyService(
    $pdo,
    new SchoolSalesCatalogMutationInfrastructure(
        $pdo,
        new PaymentAuditOutboxService($pdo, $corePdo ? new StructuredActivityAuditWriter($corePdo) : null)
    )
);
$actorId = (int) (getCurrentUserId() ?? 0);
$actorName = getCurrentUserName();
$actor = ['id' => $actorId, 'name' => $actorName, 'role' => 'accounting_admin'];

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (!verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('The request could not be verified. Refresh the page and try again.');
    }
    try {
        if (!array_key_exists('fee_policy', $_POST)) {
            throw new InvalidArgumentException('FEE_POLICY_INVALID');
        }
        $correlationId = trim((string) ($_POST['correlation_id'] ?? ''));
        if ($correlationId === '') {
            $correlationId = CatalogCorrelationId::generate();
        }
        $result = $service->update($_POST['fee_policy'], $correlationId, $actor);
        if (empty($result['committed']) || !in_array($result['audit_status'] ?? '', ['delivered', 'pending', 'failed'], true)) {
            throw new RuntimeException('FEE_POLICY_SAVE_UNCONFIRMED');
        }
        $_SESSION['payment_fee_policy_saved'] = [
            'policy' => $result['result']['fee_policy'] ?? (string) $_POST['fee_policy'],
            'audit_status' => $result['audit_status'],
        ];
        header('Location: payment-fee-policy.php');
        exit;
    } catch (Throwable $e) {
        error_log('Payment fee policy update failed: ' . get_class($e));
        $_SESSION['payment_fee_policy_error'] = $e instanceof InvalidArgumentException
            ? 'Choose one of the supported fee responsibility policies.'
            : 'The policy could not be saved. No successful confirmation was recorded.';
        header('Location: payment-fee-policy.php');
        exit;
    }
}

$saved = $_SESSION['payment_fee_policy_saved'] ?? null;
$error = $_SESSION['payment_fee_policy_error'] ?? null;
unset($_SESSION['payment_fee_policy_saved'], $_SESSION['payment_fee_policy_error']);
$current = $service->current();
$history = $service->history();

$policyShortLabels = [
    'absorb_by_school' => 'Absorb by School',
    'pass_to_student' => 'Pass to Student',
];
$policyOptions = [
    'absorb_by_school' => [
        'title' => 'Absorb the processing fee by the school',
        'short' => 'Absorb by School',
        'desc' => 'Students pay only their assessed fee amount; institutional account absorbs gateway charges.',
    ],
    'pass_to_student' => [
        'title' => 'Pass the processing fee to the student',
        'short' => 'Pass to Student',
        'desc' => 'Online checkout adds gateway processing fees transparently to the student\'s checkout total.',
    ],
];
$activeShortLabel = $policyShortLabels[$current['value']] ?? 'Absorb by School';
$deliveredCount = 0;
foreach ($history as $ev) {
    if (strtolower((string) ($ev['delivery_status'] ?? '')) === 'delivered') {
        $deliveredCount++;
    }
}

$pageTitle = 'Fee Policies';
$activeModule = 'payment';
$activePage = 'accounting_admin/payment-fee-policy';
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=7'];
$breadcrumbs = [
    ['label' => 'Accounting Admin', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Fee Policies', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui accounting-dashboard py-4" id="paymentFeePolicyPage">
    <!-- 1. Compact Header (MIS Admin + Stitch Fee Policies standard) -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-percentage" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Fee Policies</h1>
                    <span class="mgr-code-pill">fee.manage</span>
                </div>
                <p class="mgr-header__sub">Configure institutional financial responsibility for online payment processing fees.</p>
            </div>
        </div>
        <div class="mgr-header__actions text-md-end d-flex align-items-center gap-3 flex-wrap">
            <div>
                <div class="mgr-sublabel">Institution</div>
                <div class="small fw-semibold">Bestlink College of the Philippines — SMS2</div>
            </div>
            <?php paymentUserGuideButton('accounting_admin', 'fee_policy'); ?>
        </div>
    </header>

    <!-- 2. 3 Compact Status Summary Cards (3px top accent) -->
    <section class="accounting-dashboard__kpis" aria-label="Fee policy status summary">
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Active Processing Fee Policy</span>
                <span class="accounting-kpi__icon"><i class="ti ti-shield-check" aria-hidden="true"></i></span>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 my-1">
                <p class="accounting-kpi__value mb-0" style="font-size:1.3rem"><?= htmlspecialchars($activeShortLabel, ENT_QUOTES, 'UTF-8') ?></p>
                <span class="mgr-status-pill is-success">Active</span>
            </div>
            <div class="accounting-kpi__foot"><span><?= $current['persisted'] ? 'Persisted policy' : 'Default fallback (not yet persisted)' ?></span></div>
        </article>
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Policy Scope</span>
                <span class="accounting-kpi__icon"><i class="ti ti-qrcode" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value my-1" style="font-size:1.3rem">Online Payments Only</p>
            <div class="accounting-kpi__foot"><span>Applies to PayMongo QR Ph &amp; online channels; walk-in cash unaffected</span></div>
        </article>
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Recorded Policy Changes</span>
                <span class="accounting-kpi__icon"><i class="ti ti-checklist" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular my-1" style="font-size:1.3rem"><?= number_format(count($history)) ?> <?= count($history) === 1 ? 'Change' : 'Changes' ?></p>
            <div class="accounting-kpi__foot"><span><?= count($history) === 0 ? 'No changes logged yet' : ($deliveredCount === count($history) ? 'All audit events delivered' : number_format($deliveredCount) . ' of ' . number_format(count($history)) . ' delivered') ?></span></div>
        </article>
    </section>

    <!-- 3. 2-Column Main Workspace (5/7 Split) -->
    <section class="row g-4 align-items-start">
        <!-- Left (5 cols): Processing Fee Responsibility -->
        <div class="col-12 col-xl-5">
            <div class="accounting-panel">
                <div class="accounting-panel__heading">
                    <div>
                        <h2 id="feePolicyFormTitle">Processing Fee Responsibility</h2>
                        <p>Managed exclusively by Accounting Admin, separate from gateway credentials and channel settings.</p>
                    </div>
                </div>
                <form method="post" action="payment-fee-policy.php" id="feePolicyForm"
                      data-current-value="<?= htmlspecialchars($current['value'], ENT_QUOTES, 'UTF-8') ?>"
                      data-current-label="<?= htmlspecialchars($activeShortLabel, ENT_QUOTES, 'UTF-8') ?>">
                    <?= csrfField(); ?>
                    <input type="hidden" name="correlation_id" value="<?= htmlspecialchars(CatalogCorrelationId::generate(), ENT_QUOTES, 'UTF-8') ?>">

                    <div class="d-flex flex-column gap-3 mb-4" role="radiogroup" aria-labelledby="feePolicyFormTitle">
                        <?php foreach ($policyOptions as $value => $opt): $checked = ($current['value'] === $value); ?>
                            <label class="policy-radio-card <?= $checked ? 'is-selected' : '' ?>" data-policy-card="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>">
                                <input class="visually-hidden js-policy-radio" type="radio" name="fee_policy" value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" data-short-label="<?= htmlspecialchars($opt['short'], ENT_QUOTES, 'UTF-8') ?>" <?= $checked ? 'checked' : '' ?> required>
                                <div class="d-flex align-items-start justify-content-between gap-3">
                                    <div>
                                        <div class="fw-semibold mb-1"><?= htmlspecialchars($opt['title'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <p class="small text-muted mb-0"><?= htmlspecialchars($opt['desc'], ENT_QUOTES, 'UTF-8') ?></p>
                                    </div>
                                    <i class="ti <?= $checked ? 'ti-circle-check-filled text-primary' : 'ti-circle text-muted' ?> fs-5 flex-shrink-0 js-policy-icon" aria-hidden="true"></i>
                                </div>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="pt-3 border-top d-flex flex-column gap-3">
                        <p class="small text-muted mb-0"><i class="ti ti-info-circle me-1" aria-hidden="true"></i>Changes are logged with actor, timestamp, before/after state, and durable audit outbox delivery.</p>
                        <div class="d-flex justify-content-end">
                            <button class="btn btn-primary d-inline-flex align-items-center gap-1" type="submit" id="btnSaveFeePolicy">
                                <i class="ti ti-device-floppy" aria-hidden="true"></i>
                                <span>Save Fee Policy</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Right (7 cols): Policy Change History -->
        <div class="col-12 col-xl-7">
            <div class="accounting-panel">
                <div class="accounting-panel__heading">
                    <div>
                        <h2 id="feePolicyHistoryTitle">Policy Change History</h2>
                        <p>Immutable log of saved policy changes, actors, before/after states, and audit delivery.</p>
                    </div>
                </div>
                <div class="table-responsive mgr-desktop-table">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Changed Date/Time (PHT)</th>
                                <th scope="col">Actor</th>
                                <th scope="col">Before Policy</th>
                                <th scope="col">After Policy</th>
                                <th scope="col" class="text-end">Audit Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($history === []): ?>
                                <tr>
                                    <td colspan="5">
                                        <div class="mgr-modal-empty">
                                            <span class="mgr-modal-empty__icon"><i class="ti ti-history" aria-hidden="true"></i></span>
                                            <h3>No policy changes yet</h3>
                                            <p>Saved policy updates will appear here with actor and outbox audit status.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($history as $event):
                                    $beforePolicy = $event['before_state']['fee_policy'] ?? null;
                                    $afterPolicy = $event['after_state']['fee_policy'] ?? null;
                                    $beforeText = $policyShortLabels[$beforePolicy] ?? 'Unconfigured';
                                    $afterText = $policyShortLabels[$afterPolicy] ?? 'Unknown';
                                    $auditRaw = strtolower((string) ($event['delivery_status'] ?? 'pending'));
                                    $auditTone = $auditRaw === 'delivered' ? 'is-success' : ($auditRaw === 'failed' ? 'is-danger' : 'is-warning');
                                    $auditLabel = ucfirst($auditRaw);
                                ?>
                                    <tr>
                                        <td class="small text-nowrap mgr-tabular"><?= htmlspecialchars((string) $event['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>
                                            <div class="fw-semibold small"><?= htmlspecialchars((string) ($event['actor_user_name'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?></div>
                                            <small class="text-muted"><?= htmlspecialchars((string) ($event['actor_role_key'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                                        </td>
                                        <td class="small text-muted"><?= htmlspecialchars($beforeText, ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="small fw-semibold"><?= htmlspecialchars($afterText, ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="text-end"><span class="mgr-status-pill <?= $auditTone ?>"><?= htmlspecialchars($auditLabel, ENT_QUOTES, 'UTF-8') ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Mobile Stacked Cards (<768px) -->
                <div class="mgr-mobile-cards" aria-label="Policy change history mobile list">
                    <?php if ($history === []): ?>
                        <div class="mgr-modal-empty">
                            <span class="mgr-modal-empty__icon"><i class="ti ti-history" aria-hidden="true"></i></span>
                            <h3>No policy changes yet</h3>
                            <p>Saved policy updates will appear here with actor and audit status.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($history as $event):
                            $beforePolicy = $event['before_state']['fee_policy'] ?? null;
                            $afterPolicy = $event['after_state']['fee_policy'] ?? null;
                            $beforeText = $policyShortLabels[$beforePolicy] ?? 'Unconfigured';
                            $afterText = $policyShortLabels[$afterPolicy] ?? 'Unknown';
                            $auditRaw = strtolower((string) ($event['delivery_status'] ?? 'pending'));
                            $auditTone = $auditRaw === 'delivered' ? 'is-success' : ($auditRaw === 'failed' ? 'is-danger' : 'is-warning');
                            $auditLabel = ucfirst($auditRaw);
                        ?>
                            <div class="mgr-mobile-card">
                                <div class="mgr-mobile-card__row">
                                    <strong class="small mgr-tabular"><?= htmlspecialchars((string) $event['created_at'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span class="mgr-status-pill <?= $auditTone ?>"><?= htmlspecialchars($auditLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <div class="mgr-mobile-card__meta"><?= htmlspecialchars((string) ($event['actor_user_name'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string) ($event['actor_role_key'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="small mt-2">
                                    <span class="text-muted"><?= htmlspecialchars($beforeText, ENT_QUOTES, 'UTF-8') ?></span>
                                    <i class="ti ti-arrow-right mx-1 text-muted" aria-hidden="true"></i>
                                    <strong><?= htmlspecialchars($afterText, ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>
</main>
<script>
(() => {
    'use strict';
    const form = document.getElementById('feePolicyForm');
    const radios = document.querySelectorAll('.js-policy-radio');
    const syncCards = () => {
        radios.forEach((radio) => {
            const card = radio.closest('.policy-radio-card');
            const icon = card ? card.querySelector('.js-policy-icon') : null;
            if (card) card.classList.toggle('is-selected', radio.checked);
            if (icon) {
                icon.className = 'ti fs-5 flex-shrink-0 js-policy-icon ' + (radio.checked ? 'ti-circle-check-filled text-primary' : 'ti-circle text-muted');
            }
        });
    };
    radios.forEach((radio) => radio.addEventListener('change', syncCards));

    let confirmedSubmit = false;
    form?.addEventListener('submit', async (ev) => {
        if (confirmedSubmit) return;
        const checked = form.querySelector('.js-policy-radio:checked');
        const fromLabel = form.dataset.currentLabel || 'Current policy';
        const toLabel = checked ? (checked.dataset.shortLabel || checked.value) : fromLabel;
        if (window.smsPopup && typeof window.smsPopup.confirm === 'function') {
            ev.preventDefault();
            const ok = await window.smsPopup.confirm({
                title: 'Confirm Fee Policy Change',
                message: `Change online processing fee responsibility from "${fromLabel}" to "${toLabel}"? This takes effect immediately for new PayMongo / online checkout sessions and is recorded in the audit log.`,
                actionLabel: 'Save Fee Policy',
                tone: 'primary'
            });
            if (ok) {
                confirmedSubmit = true;
                form.submit();
            }
        }
    });

    window.addEventListener('DOMContentLoaded', () => {
        <?php if (is_string($error) && $error !== ''): ?>
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: 'error', title: 'Fee Policy Error', message: <?= json_encode($error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> });
        }
        <?php endif; ?>
        <?php if (is_array($saved)): ?>
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: 'success', title: 'Fee Policy Saved', message: <?= json_encode('Fee policy saved: ' . ($policyShortLabels[$saved['policy']] ?? 'Updated') . ' (Audit: ' . strtoupper((string) $saved['audit_status']) . ').', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> });
        }
        <?php endif; ?>
    });
})();
</script>
<?php paymentUserGuideDrawer('accounting_admin', 'fee_policy'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
