<?php
/**
 * SMS 2 - Payment Management Module (Admin Integration Setup)
 * PURPOSE: Manage Payment Gateway Configuration (Reads keys from .env)
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PayMongoIntegrationSecurity.php';
require_once __DIR__ . '/../../includes/PayMongoConfigurationService.php';

requireAuth();
requirePaymentPermission('integration.paymongo.manage');
global $pdo;
$corePdo = db();
if (!$corePdo) {
    http_response_code(503);
    exit('PayMongo administration is temporarily unavailable.');
}
try {
    $actor = PayMongoIntegrationSecurity::requireActiveMisActor($corePdo);
} catch (DomainException $e) {
    http_response_code(403);
    exit('Your account authority changed. Sign in again.');
}
$outbox = new PaymentAuditOutboxService($pdo, new StructuredActivityAuditWriter($corePdo));
$configurationService = new PayMongoConfigurationService(
    $pdo,
    new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox)
);

// Configuration mutation: technical PayMongo settings only.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_gateway_settings'])) {
    if (!verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('The request could not be verified. Refresh the page and try again.');
    }
    try {
        $configurationService->update($_POST, $actor);
        unset($_SESSION['paymongo_status_cache']);
        unset($_SESSION['paymongo_channel_capability_cache']);
        $_SESSION['paymongo_config_saved'] = true;
        header('Location: online-payment-integration.php');
        exit();
    } catch (DomainException|InvalidArgumentException $e) {
        $safeCode = in_array($e->getMessage(), ['GATEWAY_MODE_INVALID'], true)
            ? $e->getMessage() : 'PAYMONGO_CONFIG_INVALID';
        header('Location: online-payment-integration.php?error_code=' . rawurlencode($safeCode));
        exit();
    } catch (Throwable $e) {
        error_log('PayMongo configuration update failed: ' . get_class($e));
        header('Location: online-payment-integration.php?error_code=PAYMONGO_CONFIG_SAVE_FAILED');
        exit();
    }
}

// ==========================================
// FETCH SETTINGS FROM DATABASE
// ==========================================
$settings = [];
try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM payment_gateway_settings");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch (PDOException $e) {
    error_log('PayMongo settings lookup failed: ' . get_class($e));
    $dbError = 'Payment gateway settings are temporarily unavailable.';
}

// ==========================================
// LOAD SECURE CONFIGURATION
// ==========================================
require_once __DIR__ . '/../../config/env_loader.php';
payment_load_env(__DIR__ . '/../../.env');
$credentialMatchesPrefix = static function (string $name, string $expectedPrefix): bool {
    $value = getenv($name);
    return is_string($value) && str_starts_with(trim($value), $expectedPrefix);
};
$credentialIsPresent = static function (string $name): bool {
    $value = getenv($name);
    return is_string($value) && trim($value) !== '';
};
$credentialStatus = [
    'test' => [
        'public' => $credentialIsPresent('PAYMONGO_PK_TEST'),
        'secret' => $credentialIsPresent('PAYMONGO_SK_TEST'),
        'webhook' => $credentialIsPresent('PAYMONGO_WHSEC_TEST'),
    ],
    'live' => [
        'public' => $credentialIsPresent('PAYMONGO_PK_LIVE'),
        'secret' => $credentialIsPresent('PAYMONGO_SK_LIVE'),
        'webhook' => $credentialIsPresent('PAYMONGO_WHSEC_LIVE'),
    ],
];
$credentialFormatValid = [
    'test' => [
        'public' => $credentialMatchesPrefix('PAYMONGO_PK_TEST', 'pk_test_'),
        'secret' => $credentialMatchesPrefix('PAYMONGO_SK_TEST', 'sk_test_'),
    ],
    'live' => [
        'public' => $credentialMatchesPrefix('PAYMONGO_PK_LIVE', 'pk_live_'),
        'secret' => $credentialMatchesPrefix('PAYMONGO_SK_LIVE', 'sk_live_'),
    ],
];
$formCorrelationId = CatalogCorrelationId::generate();
$configurationSaved = ($_SESSION['paymongo_config_saved'] ?? false) === true;
unset($_SESSION['paymongo_config_saved']);
$errorMessages = [
    'GATEWAY_MODE_INVALID' => 'Select a supported PayMongo environment.',
    'PAYMONGO_CONFIG_INVALID' => 'The PayMongo configuration request is invalid.',
    'PAYMONGO_CONFIG_SAVE_FAILED' => 'The PayMongo configuration could not be saved.',
];

$pageTitle    = 'PayMongo Integration';
$activeModule = 'payment';
$activePage   = 'mis_admin/online-payment-integration';
$breadcrumbs  = [
    ['label' => 'MIS Admin', 'url' => BASE_URL . '/modules/payment/pages/mis_admin/overview.php'],
    ['label' => 'PayMongo Integration', 'url' => null],
];

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';

require_once __DIR__ . '/../../../../includes/layout-start.php';
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/payment-mis-admin.css?v=2">
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/mis/paymongo-config.css?v=5">

<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="container-fluid payment-page paymongo-config py-4" id="paymongoAdminApp" data-credential-url="<?= BASE_URL ?>/modules/payment/api/mis_admin/paymongo-credential.php">
    <div class="paymongo-page-header">
        <div>
            <div class="paymongo-eyebrow">Payment infrastructure</div>
            <h1>Online Payment Configuration</h1>
            <p>Manage payment gateway credentials, payment channels, and integration health.</p>
        </div>
        <div class="paymongo-header-actions">
            <button type="button" class="btn btn-outline-primary" id="btnTestConnection">
                <i class="ti ti-bolt me-1" aria-hidden="true"></i>Test Connection
            </button>
            <button type="button" class="btn btn-primary" id="btnRefreshStatus">
                <i class="ti ti-refresh me-1" id="iconRefreshStatus" aria-hidden="true"></i>Refresh Status
            </button>
        </div>
    </div>

    <?php if (isset($_GET['error_code'])): ?>
        <div class="alert alert-danger alert-dismissible fade show paymongo-alert" role="alert" data-sms-popup="error" data-sms-popup-title="Configuration not saved" data-sms-popup-message="<?= e($errorMessages[$_GET['error_code']] ?? 'The PayMongo request could not be completed.') ?>">
            <i class="ti ti-alert-triangle me-2" aria-hidden="true"></i>
            <strong>Configuration not saved.</strong>
            <?= e($errorMessages[$_GET['error_code']] ?? 'The PayMongo request could not be completed.') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close alert"></button>
        </div>
    <?php endif; ?>
    <?php if (isset($dbError)): ?>
        <div class="alert alert-warning paymongo-alert" role="alert"><?= e($dbError) ?></div>
    <?php endif; ?>

    <?php if ($configurationSaved): ?>
        <div class="modal fade" id="paymongoConfigSavedModal" tabindex="-1" aria-labelledby="paymongoConfigSavedTitle" aria-describedby="paymongoConfigSavedMessage" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title fs-5" id="paymongoConfigSavedTitle"><i class="ti ti-circle-check text-success me-2" aria-hidden="true"></i>Gateway configuration saved</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="paymongoConfigSavedMessage">
                        Your gateway settings were saved successfully. This confirms the configuration was stored; use <strong>Refresh Status</strong> to verify the current PayMongo connection and webhook health.
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Done</button></div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <section class="paymongo-readiness-card" id="gatewayStatusCard" aria-labelledby="gatewayStatusText">
        <div class="paymongo-readiness-icon"><i class="ti ti-shield-check" id="gatewayStatusIcon" aria-hidden="true"></i></div>
        <div class="paymongo-readiness-copy">
            <span>Online Payment Gateway</span>
            <h2 id="gatewayStatusText">Checking...</h2>
            <p id="gatewayStatusSubtext">Fetching readiness state...</p>
        </div>
        <div class="paymongo-live-indicator"><span></span>Live status</div>
    </section>

    <div class="paymongo-health-grid">
        <article class="paymongo-health-card" id="apiConnectionCard">
            <div class="paymongo-health-icon"><i class="ti ti-plug-connected" id="apiConnectionIcon" aria-hidden="true"></i></div>
            <div>
                <span>PayMongo API Connection</span>
                <h3 id="apiConnectionText">Checking...</h3>
                <p id="apiConnectionSubtext">Verifying credentials...</p>
                <small class="text-muted" id="providerVerificationFreshness" aria-live="polite">Provider verification age unavailable.</small>
            </div>
        </article>
        <article class="paymongo-health-card" id="webhookStatusCard">
            <div class="paymongo-health-icon"><i class="ti ti-webhook" id="webhookStatusIcon" aria-hidden="true"></i></div>
            <div>
                <span>Webhook Status</span>
                <h3 id="webhookStatusText">Checking...</h3>
                <p id="webhookStatusSubtext">Inspecting remote registration...</p>
            </div>
        </article>
    </div>

    <section class="paymongo-panel paymongo-webhook-panel">
        <div class="paymongo-panel-heading">
            <div>
                <span class="paymongo-section-icon"><i class="ti ti-webhook" aria-hidden="true"></i></span>
                <div><h2>Webhook Configuration Details</h2><p>Endpoint registration and latest connection test.</p></div>
            </div>
            <span class="paymongo-security-pill"><i class="ti ti-lock" aria-hidden="true"></i>Protected endpoint</span>
        </div>
        <div class="paymongo-webhook-grid">
            <div class="paymongo-detail paymongo-detail-wide">
                <span>Expected Webhook URL</span>
                <div class="paymongo-webhook-url-row">
                    <strong id="expectedWebhookUrl">Checking...</strong>
                    <button type="button" class="paymongo-copy-url" id="copyWebhookUrl" title="Copy webhook URL" aria-label="Copy expected webhook URL"><i class="ti ti-copy" aria-hidden="true"></i><span>Copy</span></button>
                </div>
            </div>
            <div class="paymongo-detail">
                <span>URL Status</span>
                <strong id="webhookUrlStatus">UNVERIFIED</strong>
            </div>
            <div class="paymongo-detail">
                <span>Last Test Event</span>
                <strong id="lastTestEvent">Never Tested</strong>
            </div>
        </div>
    </section>

    <form action="" method="POST" id="paymongoConfigurationForm">
        <?= csrfField(); ?>
        <input type="hidden" name="correlation_id" value="<?= e($formCorrelationId) ?>">

        <div class="paymongo-config-grid">
            <div class="paymongo-config-main">
                <section class="paymongo-panel">
                    <div class="paymongo-panel-heading">
                        <div>
                            <span class="paymongo-section-icon"><i class="ti ti-adjustments" aria-hidden="true"></i></span>
                            <div><h2>Payment Environment Mode</h2><p>Choose which protected credential set is used for student checkout.</p></div>
                        </div>
                    </div>
                    <div class="paymongo-field-block">
                        <label class="form-label" for="gatewayModeSelect">Active environment</label>
                        <select class="form-select" id="gatewayModeSelect" name="gateway_mode">
                            <option value="test" <?= (isset($settings['gateway_mode']) && $settings['gateway_mode'] === 'test') ? 'selected' : '' ?>>Test Mode (Sandbox / Staging Simulation)</option>
                            <option value="live" <?= (isset($settings['gateway_mode']) && $settings['gateway_mode'] === 'live') ? 'selected' : '' ?>>Live Mode (Production / Real Payments)</option>
                        </select>
                        <div class="paymongo-inline-note"><i class="ti ti-info-circle" aria-hidden="true"></i>Switching modes directs new student checkouts to the selected PayMongo environment after you save.</div>
                    </div>
                </section>

                <section class="paymongo-panel">
                    <div class="paymongo-panel-heading">
                        <div>
                            <span class="paymongo-section-icon"><i class="ti ti-key" aria-hidden="true"></i></span>
                            <div><h2>PayMongo API Configuration</h2><p>Keys stay masked until an authorized MIS Admin views or copies one.</p></div>
                        </div>
                    </div>
                    <div class="paymongo-credential-grid">
                        <?php foreach (['test' => ['Test Credentials', 'Sandbox', 'ti-flask'], 'live' => ['Live Credentials', 'Production', 'ti-shield-lock']] as $modeKey => $credentialMeta): ?>
                            <div class="paymongo-credential-group <?= $modeKey === 'live' ? 'is-live' : 'is-test' ?>">
                                <div class="paymongo-credential-header">
                                    <span class="paymongo-credential-icon"><i class="ti <?= e($credentialMeta[2]) ?>" aria-hidden="true"></i></span>
                                    <div><h3><?= e($credentialMeta[0]) ?></h3><span><?= e($credentialMeta[1]) ?></span></div>
                                </div>
                                <?php foreach (['public' => 'Public Key', 'secret' => 'Secret Key', 'webhook' => 'Webhook Signing Secret'] as $credentialKey => $credentialLabel): ?>
                                    <?php
                                    $credentialPresent = $credentialStatus[$modeKey][$credentialKey];
                                    $credentialValid = $credentialKey === 'webhook' || $credentialFormatValid[$modeKey][$credentialKey];
                                    $credentialStatusLabel = !$credentialPresent ? 'Not configured' : (!$credentialValid ? 'Wrong key type' : 'Configured');
                                    ?>
                                    <div class="paymongo-credential-row" data-mode="<?= e($modeKey) ?>" data-credential="<?= e($credentialKey) ?>" data-configured="<?= $credentialStatus[$modeKey][$credentialKey] ? '1' : '0' ?>">
                                        <div class="paymongo-credential-meta">
                                            <span><?= e($credentialLabel) ?></span>
                                            <strong><?= e($credentialStatusLabel) ?></strong>
                                        </div>
                                        <div class="paymongo-credential-value-wrap">
                                            <code class="paymongo-mask" aria-live="polite" aria-label="<?= e($credentialLabel . ' is ' . $credentialStatusLabel) ?>"><?= $credentialPresent ? '••••••••••••••••' : '—' ?></code>
                                            <button class="paymongo-key-action paymongo-key-view" type="button" <?= $credentialStatus[$modeKey][$credentialKey] ? '' : 'disabled' ?> aria-label="Show <?= e($credentialLabel) ?>" title="Show key"><i class="ti ti-eye" aria-hidden="true"></i></button>
                                            <button class="paymongo-key-action paymongo-key-copy" type="button" <?= $credentialStatus[$modeKey][$credentialKey] ? '' : 'disabled' ?> aria-label="Copy <?= e($credentialLabel) ?>" title="Copy key"><i class="ti ti-copy" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                                <div class="paymongo-credential-note"><i class="ti ti-lock" aria-hidden="true"></i><?= $modeKey === 'test' ? 'Sandbox keys are used for simulation and QA.' : 'Production keys are managed through protected server environment variables.' ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            </div>

            <aside class="paymongo-config-side">
                <section class="paymongo-panel">
                    <div class="paymongo-panel-heading">
                        <div>
                            <span class="paymongo-section-icon"><i class="ti ti-wallet" aria-hidden="true"></i></span>
                            <div><h2>Active Payment Channels</h2><p>Channels available to students for the selected environment.</p></div>
                        </div>
                    </div>
                    <?php
                    $channelUi = [
                        'card' => ['Card / Debit', 'Visa and supported debit or credit cards', 'visa.jpg'],
                        'gcash' => ['GCash', 'E-wallet', 'gcash.jpg'],
                        'maya' => ['Maya', 'E-wallet', 'maya.jpg'],
                        'qrph' => ['QR Ph', 'National standard', 'qrph logo.jpg'],
                    ];
                    foreach ($channelUi as $channelCode => [$channelName, $channelDescription, $channelImage]):
                        $defaultEnabled = ($settings['gateway_mode'] ?? 'test') === 'test';
                        $channelEnabled = ($settings[($settings['gateway_mode'] ?? 'test') . '_channel_' . $channelCode] ?? ($defaultEnabled ? '1' : '0')) === '1';
                    ?>
                        <div class="paymongo-channel-row" id="container_<?= e($channelCode) ?>" data-channel-code="<?= e($channelCode) ?>">
                            <div class="paymongo-channel-brand">
                                <span class="paymongo-channel-icon"><img src="<?= BASE_URL ?>/modules/payment/assets/images/<?= rawurlencode($channelImage) ?>" alt="<?= e($channelName) ?> logo"></span>
                                <div><h3><?= e($channelName) ?></h3><span><?= e($channelDescription) ?></span></div>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input channel-toggle" type="checkbox" role="switch" id="<?= e($channelCode) ?>Switch" name="channel_<?= e($channelCode) ?>" value="1" aria-label="Enable <?= e($channelName) ?>" <?= $channelEnabled ? 'checked' : '' ?>>
                            </div>
                            <div id="status_<?= e($channelCode) ?>" class="paymongo-channel-status" aria-live="polite"></div>
                        </div>
                    <?php endforeach; ?>
                    <div class="paymongo-inline-note mt-3" id="channelPolicyNote"><i class="ti ti-info-circle" aria-hidden="true"></i></div>
                    <div id="hidden_channels_msg" class="small text-muted mt-2" style="display:none">Unavailable channels are hidden because they are not active for this PayMongo account.</div>
                </section>

                <button type="submit" name="save_gateway_settings" class="btn btn-primary paymongo-save-button">
                    <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save Gateway Configuration
                </button>
            </aside>
        </div>
    </form>
</div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const paymongoApp = document.getElementById('paymongoAdminApp');
    const gatewaySelect = document.getElementById('gatewayModeSelect');

    // Polling UI Elements
    const btnRefresh = document.getElementById('btnRefreshStatus');
    const iconRefresh = document.getElementById('iconRefreshStatus');
    const btnTestConnection = document.getElementById('btnTestConnection');
    const csrfToken = document.querySelector('input[name="csrf_token"]').value;

    // Resolves with null when the person cancels the password prompt.
    async function requestCredential(row, purpose, password = '') {
        const fields = {
            csrf_token: csrfToken,
            mode: row.dataset.mode,
            credential: row.dataset.credential,
            purpose: purpose
        };
        if (password !== '') fields.actor_password = password;
        const body = new URLSearchParams(fields);
        const response = await fetch(paymongoApp.dataset.credentialUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
            },
            body: body.toString()
        });
        const payload = await response.json();
        if (payload.error === 'PASSWORD_CONFIRMATION_REQUIRED') {
            const decision = await window.smsPopup.confirm({
                tone: 'primary', icon: 'ti-key', title: 'Confirm Your Password',
                subtitle: 'MIS Admin clearance required • Security action',
                impactTitle: 'Protected PayMongo key',
                impact: 'This key controls the PayMongo account. Opening it is recorded in Security Monitoring.',
                password: true, passwordLabel: 'Your current password',
                actionLabel: purpose === 'copy' ? 'Copy Key' : 'Show Key', actionIcon: 'ti-key'
            });
            return decision ? requestCredential(row, purpose, decision.password) : null;
        }
        if (payload.error === 'PASSWORD_INCORRECT') {
            await window.smsPopup.notify({type: 'error', title: 'Key not opened', message: 'Your current password is incorrect.'});
            return null;
        }
        if (payload.error === 'TOO_MANY_REQUESTS') {
            await window.smsPopup.notify({type: 'warning', title: 'Too many requests', message: 'Too many key requests. Try again in a few minutes.'});
            return null;
        }
        if (!response.ok || !payload.ok || typeof payload.value !== 'string') {
            throw new Error('The credential could not be accessed.');
        }
        return payload.value;
    }

    document.querySelectorAll('.paymongo-credential-row[data-configured="1"]').forEach((row) => {
        const output = row.querySelector('.paymongo-mask');
        const viewButton = row.querySelector('.paymongo-key-view');
        const copyButton = row.querySelector('.paymongo-key-copy');
        const maskedValue = '••••••••••••••••';

        viewButton.addEventListener('click', async () => {
            if (row.dataset.visible === '1') {
                output.textContent = maskedValue;
                row.dataset.visible = '0';
                viewButton.innerHTML = '<i class="ti ti-eye" aria-hidden="true"></i>';
                viewButton.setAttribute('aria-label', 'Show key');
                viewButton.title = 'Show key';
                return;
            }
            viewButton.disabled = true;
            try {
                const credentialValue = await requestCredential(row, 'view');
                if (credentialValue === null) return;
                output.textContent = credentialValue;
                row.dataset.visible = '1';
                viewButton.innerHTML = '<i class="ti ti-eye-off" aria-hidden="true"></i>';
                viewButton.setAttribute('aria-label', 'Hide key');
                viewButton.title = 'Hide key';
            } catch (error) {
                output.textContent = 'Access unavailable';
                window.setTimeout(() => { output.textContent = maskedValue; }, 1800);
            } finally {
                viewButton.disabled = false;
            }
        });

        copyButton.addEventListener('click', async () => {
            copyButton.disabled = true;
            try {
                const credentialValue = await requestCredential(row, 'copy');
                if (credentialValue === null) return;
                await navigator.clipboard.writeText(credentialValue);
                copyButton.innerHTML = '<i class="ti ti-check" aria-hidden="true"></i>';
                copyButton.title = 'Copied';
            } catch (error) {
                copyButton.innerHTML = '<i class="ti ti-alert-triangle" aria-hidden="true"></i>';
                copyButton.title = 'Copy failed';
            } finally {
                window.setTimeout(() => {
                    copyButton.innerHTML = '<i class="ti ti-copy" aria-hidden="true"></i>';
                    copyButton.title = 'Copy key';
                    copyButton.disabled = false;
                }, 1400);
            }
        });
    });

    const ui = {
        api: {
            card: document.getElementById('apiConnectionCard'),
            text: document.getElementById('apiConnectionText'),
            icon: document.getElementById('apiConnectionIcon'),
            sub: document.getElementById('apiConnectionSubtext')
        },
        webhook: {
            card: document.getElementById('webhookStatusCard'),
            text: document.getElementById('webhookStatusText'),
            icon: document.getElementById('webhookStatusIcon'),
            sub: document.getElementById('webhookStatusSubtext')
        },
        gateway: {
            card: document.getElementById('gatewayStatusCard'),
            text: document.getElementById('gatewayStatusText'),
            icon: document.getElementById('gatewayStatusIcon'),
            sub: document.getElementById('gatewayStatusSubtext')
        }
    };

    const channels = {
        test: <?= json_encode(array_combine(['card', 'gcash', 'maya', 'qrph'], array_map(static fn(string $code): bool => ($settings['test_channel_' . $code] ?? '1') === '1', ['card', 'gcash', 'maya', 'qrph'])), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        live: <?= json_encode(array_combine(['card', 'gcash', 'maya', 'qrph'], array_map(static fn(string $code): bool => ($settings['live_channel_' . $code] ?? '0') === '1', ['card', 'gcash', 'maya', 'qrph'])), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
    };

    const channelCodes = ['card', 'gcash', 'maya', 'qrph'];
    const switches = Object.fromEntries(channelCodes.map(code => [code, document.getElementById(code + 'Switch')]));

    function updateFields() {
        const mode = gatewaySelect.value;
        channelCodes.forEach(code => {
            const row = document.getElementById('container_' + code);
            const visible = mode === 'test' || code === 'qrph';
            if (row) row.style.display = visible ? '' : 'none';
            if (switches[code]) {
                switches[code].disabled = !visible;
                switches[code].checked = !!channels[mode][code];
            }
        });
        const note = document.getElementById('channelPolicyNote');
        if (note) note.innerHTML = mode === 'test'
            ? '<i class="ti ti-info-circle" aria-hidden="true"></i>Test mode supports Card / Debit, GCash, Maya, and QR Ph. Enable only methods configured for your PayMongo test account.'
            : '<i class="ti ti-info-circle" aria-hidden="true"></i>Live mode is restricted to QR Ph. Other payment methods are hidden and rejected by the server.';
    }

    // Polling Logic
    let pollTimer;
    let statusRequestSequence = 0;
    let latestProviderCheckSequence = 0;
    let providerStatusChecked = false;
    let statusRequestInFlight = false;
    let channelsRequestInFlight = false;
    let lastProviderCheckAttempt = 0;
    let lastVisiblePoll = 0;
    
    function setCardState(cardObj, statusStr, color, iconClass, subMessage) {
        cardObj.card.dataset.state = color;
        cardObj.text.textContent = statusStr;
        cardObj.icon.className = iconClass;
        cardObj.sub.textContent = subMessage;
    }

    function fetchStatus(force = false, providerCheck = false) {
        if (statusRequestInFlight) return;
        statusRequestInFlight = true;
        if (providerCheck) lastProviderCheckAttempt = Date.now();
        const requestSequence = ++statusRequestSequence;
        if (providerCheck) {
            latestProviderCheckSequence = requestSequence;
            providerStatusChecked = true;
        }

        if (force) {
            iconRefresh.classList.add('fa-spin');
            btnRefresh.disabled = true;
            btnRefresh.setAttribute('aria-busy', 'true');
        }

        const query = new URLSearchParams();
        if (force) query.set('force', '1');
        if (providerCheck) query.set('provider_check', '1');
        const url = '../../api/paymongo/status.php' + (query.size ? '?' + query.toString() : '');

        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (data.error) throw new Error(data.error);

                // A late local-only poll must not overwrite a newer explicit provider check.
                if (!providerCheck && requestSequence < latestProviderCheckSequence) return;
                const renderProviderStatus = providerCheck || !providerStatusChecked;

                if (renderProviderStatus) {
                const verification = data.verification || {};
                const freshness = document.getElementById('providerVerificationFreshness');
                if (freshness) {
                    if (!verification.checked_at) {
                        freshness.textContent = 'Provider-specific verification has not been recorded.';
                    } else {
                        const age = Number(verification.age_seconds || 0);
                        const ageLabel = age < 60 ? `${age}s ago` : `${Math.floor(age / 60)}m ago`;
                        freshness.textContent = `Last provider check: ${ageLabel} · ${String(verification.source || 'unknown').replaceAll('_', ' ')}${verification.stale ? ' · STALE' : ''}${verification.status === 'FAILED' ? ' · latest check failed' : ''}`;
                    }
                }
                // API CARD
                if (data.api.connected && data.provider_check === true) {
                    setCardState(ui.api, 'Connected', 'success', 'ti ti-plug-connected', data.api.message);
                } else {
                    const apiLabels = {
                        AUTHENTICATION_FAILED: 'Auth Failed',
                        CONFIGURATION_ERROR: 'Configuration Error',
                        CREDENTIAL_FORMAT_INVALID: 'Wrong Key Type',
                        NETWORK_ERROR: 'Network Error',
                        TIMEOUT: 'Timed Out',
                        PROVIDER_ERROR: 'Provider Error',
                        NOT_CHECKED: ['CONNECTED', 'AUTHENTICATION_FAILED', 'CONFIGURATION_ERROR', 'NETWORK_ERROR', 'TIMEOUT', 'PROVIDER_ERROR'].includes(data.last_test?.status)
                            ? 'Last Test: ' + data.last_test.status.replaceAll('_', ' ')
                            : 'Not Checked',
                    };
                    const apiColors = { AUTHENTICATION_FAILED: 'danger', CONFIGURATION_ERROR: 'warning', CREDENTIAL_FORMAT_INVALID: 'warning', NETWORK_ERROR: 'danger', TIMEOUT: 'danger', PROVIDER_ERROR: 'danger' };
                    const apiIcons = { AUTHENTICATION_FAILED: 'ti ti-circle-x', CONFIGURATION_ERROR: 'ti ti-settings-exclamation', CREDENTIAL_FORMAT_INVALID: 'ti ti-key-off', NETWORK_ERROR: 'ti ti-wifi-off', TIMEOUT: 'ti ti-clock-exclamation', PROVIDER_ERROR: 'ti ti-alert-triangle' };
                    const category = data.api.status || 'PROVIDER_ERROR';
                    setCardState(ui.api, apiLabels[category] || 'Unavailable', apiColors[category] || 'secondary', apiIcons[category] || 'ti ti-plug', data.api.message || 'Provider status is unavailable.');
                }

                // WEBHOOK CARD
                if (data.webhook.status === 'ready') {
                    setCardState(ui.webhook, 'Ready', 'success', 'ti ti-webhook', data.webhook.message);
                } else if (data.webhook.status === 'url_mismatch') {
                    setCardState(ui.webhook, 'URL Mismatch', 'danger', 'ti ti-link-off', data.webhook.message);
                } else if (data.webhook.status === 'configured_but_invalid') {
                    setCardState(ui.webhook, 'Invalid Config', 'warning', 'ti ti-alert-triangle', data.webhook.message);
                } else {
                    setCardState(ui.webhook, 'Not Ready', 'secondary', 'ti ti-link-off', data.webhook.message);
                }

                // GATEWAY CARD
                const gatewayMessage = data.gateway.message;
                if (data.gateway.status === 'TEST READY') {
                    setCardState(ui.gateway, 'TEST READY', 'success', 'ti ti-player-play', gatewayMessage);
                } else if (data.gateway.status === 'TEST NOT READY') {
                    setCardState(ui.gateway, 'TEST NOT READY', 'danger', 'ti ti-ban', gatewayMessage);
                } else if (data.gateway.status === 'LIVE READY') {
                    setCardState(ui.gateway, 'LIVE READY', 'primary', 'ti ti-shield-check', gatewayMessage);
                } else if (data.gateway.status === 'LIVE ACTIVE') {
                    setCardState(ui.gateway, 'LIVE ACTIVE', 'success', 'ti ti-checks', gatewayMessage);
                } else if (data.gateway.status === 'LIVE NOT READY') {
                    setCardState(ui.gateway, 'LIVE NOT READY', 'danger', 'ti ti-ban', gatewayMessage);
                } else {
                    setCardState(ui.gateway, 'NOT READY', 'secondary', 'ti ti-player-stop', gatewayMessage);
                }
                }

                document.getElementById('expectedWebhookUrl').textContent = data.webhook.expected_url || 'Unavailable';
                document.getElementById('webhookUrlStatus').textContent = data.webhook.url_status || 'UNVERIFIED';
                const lastTestStatus = data.last_test?.status;
                document.getElementById('lastTestEvent').textContent = lastTestStatus
                    ? lastTestStatus.replaceAll('_', ' ')
                    : 'Never Tested';

            })
            .catch(err => {
                if (!providerCheck && (requestSequence < latestProviderCheckSequence || providerStatusChecked)) return;
                setCardState(ui.api, 'Error', 'danger', 'ti ti-alert-triangle', 'Failed to fetch status.');
                setCardState(ui.webhook, 'Error', 'danger', 'ti ti-alert-triangle', 'Failed to fetch status.');
                setCardState(ui.gateway, 'Error', 'danger', 'ti ti-alert-triangle', 'Failed to fetch status.');
            })
            .finally(() => {
                statusRequestInFlight = false;
                if (force) {
                    iconRefresh.classList.remove('fa-spin');
                    btnRefresh.disabled = false;
                    btnRefresh.removeAttribute('aria-busy');
                }
            });
    }

    function renderChannelStatus(channelCode, statusData) {
        const div = document.getElementById('status_' + channelCode);
        const container = document.getElementById('container_' + channelCode);
        if (!div || !container) return;

        const policyAllowed = gatewaySelect.value !== 'live' || channelCode === 'qrph';
        if (!policyAllowed || statusData.policy_allowed === false) {
            container.style.display = 'none';
            if (switches[channelCode]) switches[channelCode].disabled = true;
            return true;
        }
        
        let html = '';
        if (statusData.status === 'TEST_ONLY_UNVERIFIED') {
            html = `<span class="text-info"><i class="ti ti-flask me-1"></i>Enabled for test mode only; provider capability unverified</span>`;
        } else if (statusData.status === 'AVAILABLE' || statusData.status === 'VERIFIED_ACTIVE') {
            html = `<span class="text-success"><i class="ti ti-circle-check me-1"></i>Provider channel verified and enabled for students</span>`;
        } else if (statusData.status === 'UNVERIFIED') {
            html = `<span class="text-warning"><i class="ti ti-help-circle me-1"></i>${statusData.message || 'Channel capability unverified'}</span>`;
        } else if (statusData.status === 'DISABLED_BY_CONFIGURATION') {
            html = `<span class="text-muted"><i class="ti ti-toggle-left me-1"></i>${statusData.message}</span>`;
        } else if (statusData.status === 'DISABLED_BY_CONFIGURATION' || statusData.status === 'DISABLED_BY_ADMIN') {
            html = `<span class="text-muted"><i class="ti ti-toggle-left me-1"></i>${statusData.message}</span>`;
        } else if (statusData.status === 'NOT_ACTIVE_IN_PAYMONGO') {
            html = `<span class="text-danger"><i class="ti ti-circle-x me-1"></i>${statusData.message}</span>`;
        } else if (statusData.status === 'NOT_CHECKED') {
            html = `<span class="text-muted"><i class="ti ti-help-circle me-1"></i>${statusData.message}</span>`;
        } else {
            html = `<span class="text-secondary"><i class="ti ti-ban me-1"></i>${statusData.message}</span>`;
        }
        div.innerHTML = html;

        if (statusData.status === 'NOT_CHECKED' || statusData.status === 'TEST_ONLY_UNVERIFIED' || statusData.status === 'UNVERIFIED') {
            container.style.display = 'block';
            return false;
        }

        if (statusData.policy_allowed === false) {
            container.style.display = 'none';
            return true;
        }

        // Channel settings remain visible until an explicit provider check proves
        // that PayMongo does not support the method.
        if (statusData.provider_active === false) {
            container.style.display = 'none';
            return true; // indicates it was hidden
        } else {
            container.style.display = '';
            return false;
        }
    }

    function fetchChannelsStatus() {
        if (channelsRequestInFlight) return;
        channelsRequestInFlight = true;
        const mode = gatewaySelect.value;
        const url = '../../api/paymongo/channels.php?mode=' + mode;
        
        // Show loading state
        channelCodes.forEach(c => {
            const div = document.getElementById('status_' + c);
            const container = document.getElementById('container_' + c);
            const policyAllowed = mode !== 'live' || c === 'qrph';
            if (container) container.style.display = policyAllowed ? '' : 'none';
            if (switches[c]) switches[c].disabled = !policyAllowed;
            if (policyAllowed && div) div.innerHTML = '<span class="text-muted"><i class="ti ti-loader me-1"></i>Checking...</span>';
            if (!policyAllowed && div) div.textContent = '';
        });
        
        const hiddenMsg = document.getElementById('hidden_channels_msg');
        if (hiddenMsg) hiddenMsg.style.display = 'none';

        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (data.error) throw new Error(data.error);
                if (data.channels) {
                    let hiddenCount = 0;
                    Object.keys(data.channels).forEach(channelCode => {
                        if (switches[channelCode] && typeof data.channels[channelCode].admin_enabled === 'boolean') {
                            channels[mode][channelCode] = data.channels[channelCode].admin_enabled;
                            switches[channelCode].checked = data.channels[channelCode].admin_enabled;
                        }
                        if (renderChannelStatus(channelCode, data.channels[channelCode])) {
                            hiddenCount++;
                        }
                    });
                    
                    if (hiddenCount > 0 && hiddenMsg) {
                        hiddenMsg.style.display = 'block';
                    }
                }
            })
            .catch(err => {
                channelCodes.forEach(c => {
                    const div = document.getElementById('status_' + c);
                    const container = document.getElementById('container_' + c);
                    const policyAllowed = mode !== 'live' || c === 'qrph';
                    if (container) container.style.display = policyAllowed ? '' : 'none';
                    if (policyAllowed && div) div.innerHTML = '<span class="text-danger"><i class="ti ti-alert-triangle me-1"></i>Error checking capability</span>';
                });
            })
            .finally(() => {
                channelsRequestInFlight = false;
            });
    }

    gatewaySelect.addEventListener('change', function() {
        updateFields();
        fetchChannelsStatus(); // Re-fetch capabilities for the new mode
    });

    // Event listener for manual toggles to update the status text instantly 
    // (though real save happens on form submit)
    document.querySelectorAll('.channel-toggle').forEach(el => {
        el.addEventListener('change', function() {
            // Re-fetch to reflect the new state against the provider state
            // Actually, we need to save to DB to see it, OR we can mock the UI change.
            // Since it's complicated, we just let them save. But let's show a "Not saved" indicator.
            const channel = this.id.replace('Switch', '');
            channels[gatewaySelect.value][channel] = this.checked;
            const div = document.getElementById('status_' + channel);
            if (div) div.innerHTML = `<span class="text-warning"><i class="ti ti-alert-circle me-1"></i>Unsaved change. Click save to apply.</span>`;
        });
    });

    let connectionTestRunning = false;
    btnTestConnection.addEventListener('click', () => {
        if (connectionTestRunning) return;
        connectionTestRunning = true;
        btnTestConnection.disabled = true;
        btnTestConnection.setAttribute('aria-busy', 'true');
        btnTestConnection.querySelector('i')?.classList.add('fa-spin');
        const body = new URLSearchParams({
            csrf_token: csrfToken,
            correlation_id: crypto.randomUUID(),
        });
        fetch('../../api/paymongo/test-connection.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
            body: body.toString(),
        })
            .then(res => res.json().then(data => ({ok: res.ok, data})))
            .then(({ok, data}) => {
                const label = data.status || data.error || 'PROVIDER_ERROR';
                setCardState(ui.api, label.replaceAll('_', ' '), ok ? 'success' : 'danger', ok ? 'ti ti-plug-connected' : 'ti ti-alert-triangle', data.message || 'Connection test completed.');
                document.getElementById('lastTestEvent').textContent = label.replaceAll('_', ' ');
                if (ok && label === 'CONNECTED') {
                    // Authentication alone is not integration readiness. Refresh webhook,
                    // environment, and channel health from PayMongo before showing READY.
                    fetchStatus(true, true);
                } else {
                    providerStatusChecked = true;
                    const modeLabel = gatewaySelect.value === 'live' ? 'LIVE' : 'TEST';
                    setCardState(ui.gateway, modeLabel + ' NOT READY', 'danger', 'ti ti-ban', 'PayMongo authentication failed; integration readiness is not verified.');
                    setCardState(ui.webhook, 'Not Verified', 'warning', 'ti ti-alert-triangle', 'Webhook readiness cannot be verified until PayMongo authentication succeeds.');
                }
            })
            .catch(() => {
                providerStatusChecked = true;
                const modeLabel = gatewaySelect.value === 'live' ? 'LIVE' : 'TEST';
                setCardState(ui.api, 'NETWORK ERROR', 'danger', 'ti ti-alert-triangle', 'The connection test could not be completed.');
                setCardState(ui.gateway, modeLabel + ' NOT READY', 'danger', 'ti ti-ban', 'The provider connection failed; integration readiness is not verified.');
                setCardState(ui.webhook, 'Not Verified', 'warning', 'ti ti-alert-triangle', 'Webhook readiness cannot be verified until PayMongo authentication succeeds.');
            })
            .finally(() => {
                connectionTestRunning = false;
                btnTestConnection.disabled = false;
                btnTestConnection.removeAttribute('aria-busy');
                btnTestConnection.querySelector('i')?.classList.remove('fa-spin');
            });
    });

    btnRefresh.addEventListener('click', () => {
        fetchStatus(true, true);
        fetchChannelsStatus();
    });

    document.getElementById('copyWebhookUrl')?.addEventListener('click', async function () {
        const webhookUrl = document.getElementById('expectedWebhookUrl')?.textContent?.trim() || '';
        if (webhookUrl === '' || webhookUrl === 'Checking...' || webhookUrl === 'Unavailable') return;
        const original = this.innerHTML;
        try {
            await navigator.clipboard.writeText(webhookUrl);
            this.innerHTML = '<i class="ti ti-check" aria-hidden="true"></i><span>Copied</span>';
        } catch (error) {
            this.innerHTML = '<i class="ti ti-alert-triangle" aria-hidden="true"></i><span>Failed</span>';
        } finally {
            window.setTimeout(() => { this.innerHTML = original; }, 1400);
        }
    });
    
    // Initialize
    updateFields();
    const savedConfigModal = document.getElementById('paymongoConfigSavedModal');
    if (savedConfigModal && window.bootstrap?.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(savedConfigModal).show();
    }
    // Restore the same-configuration session result when available; if none exists,
    // perform the read-only provider/webhook check automatically on page entry.
    fetchStatus(false, true);
    fetchChannelsStatus();
    
    // Poll local state at 30 seconds and provider state no more than once per 5 minutes.
    lastVisiblePoll = Date.now();
    pollTimer = setInterval(() => {
        if (document.visibilityState !== 'visible') return;
        lastVisiblePoll = Date.now();
        fetchStatus(false, Date.now() - lastProviderCheckAttempt >= 300000);
        fetchChannelsStatus();
    }, 30000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && Date.now() - lastVisiblePoll >= 30000) {
            lastVisiblePoll = Date.now();
            fetchStatus(false, Date.now() - lastProviderCheckAttempt >= 300000);
            fetchChannelsStatus();
        }
    });
});
</script>

<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
