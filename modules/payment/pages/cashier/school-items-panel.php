<?php if (count(get_included_files()) === 1) { http_response_code(404); exit; } ?>
<form method="post" id="saleForm" class="mb-4">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="complete_sale" value="1">
    <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars(bin2hex(random_bytes(16)), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="student_id" id="saleStudentId">
    <input type="hidden" name="items_json" id="saleItemsJson">

    <div class="row g-4">
        <div class="col-lg-4">
            <section class="accounting-panel h-100" aria-labelledby="posStep1Title">
                <div class="accounting-panel__heading">
                    <div>
                        <h2 id="posStep1Title" class="mb-0"><i class="ti ti-user-search text-primary me-1" aria-hidden="true"></i>1. Student</h2>
                        <p class="mb-0">Find student to load eligible approved items.</p>
                    </div>
                </div>
                <div class="input-group">
                    <span class="input-group-text"><i class="ti ti-id-badge-2" aria-hidden="true"></i></span>
                    <input id="saleStudentNumber" class="form-control" placeholder="Student number" autocomplete="off">
                    <button type="button" id="findSaleStudent" class="btn btn-primary fw-semibold"><i class="ti ti-search" aria-hidden="true"></i><span>Find</span></button>
                </div>
                <div id="saleStudentInfo" class="d-none mt-3 mgr-drawer-section mb-0">
                    <strong id="saleStudentName" class="d-block"></strong>
                    <div class="small text-muted" id="saleStudentMeta"></div>
                </div>
            </section>
        </div>

        <div class="col-lg-8">
            <section class="accounting-panel h-100" aria-labelledby="posStep2Title">
                <div class="accounting-panel__heading flex-wrap">
                    <div>
                        <h2 id="posStep2Title" class="mb-0"><i class="ti ti-shopping-bag text-primary me-1" aria-hidden="true"></i>2. Approved School Items</h2>
                        <p class="mb-0">Items are filtered by the selected student's program and year level.</p>
                    </div>
                    <input id="catalogSearch" type="search" class="form-control form-control-sm" style="max-width:260px" placeholder="Search or scan SKU / code + Enter…" disabled aria-label="Search or scan school item SKU">
                </div>

                <div id="catalogState" class="small text-muted mb-0" role="status" aria-live="polite">Search a student to load eligible school items.</div>

                <div id="catalogItems" class="d-none">
                    <div class="table-responsive mgr-desktop-table">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Category</th>
                                    <th>Item / Variant</th>
                                    <th>Stock</th>
                                    <th class="text-end">Price</th>
                                    <th style="width:110px">Qty</th>
                                </tr>
                            </thead>
                            <tbody id="catalogRows"></tbody>
                        </table>
                    </div>
                    <div id="catalogMobile" class="mgr-mobile-cards" aria-label="Eligible school items mobile list"></div>
                </div>

                <div class="row g-3 mt-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-muted" for="saleTotal">Sale Total (₱)</label>
                        <input id="saleTotal" class="form-control fw-bold mgr-tabular" readonly value="0.00">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-muted" for="saleCash">Cash Received (₱)</label>
                        <input name="cash_received" id="saleCash" class="form-control mgr-tabular" type="number" min="0" step="0.01" required placeholder="0.00">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-muted" for="saleChange">Change (₱)</label>
                        <input id="saleChange" class="form-control fw-semibold text-success mgr-tabular" readonly value="0.00">
                    </div>
                </div>
                <div id="saleQuickTenderBar" class="d-flex flex-wrap align-items-center gap-1 mt-2" role="group" aria-label="Quick cash tender amounts">
                    <span class="small text-muted fw-semibold me-1"><i class="ti ti-bolt me-1" aria-hidden="true"></i>Quick Tender:</span>
                    <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" data-quick-tender="exact"><i class="ti ti-checks" aria-hidden="true"></i><span>Exact</span></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary mgr-tabular" data-quick-tender="10000">+₱100</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary mgr-tabular" data-quick-tender="20000">+₱200</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary mgr-tabular" data-quick-tender="50000">+₱500</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary mgr-tabular" data-quick-tender="100000">+₱1,000</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-quick-tender="clear"><i class="ti ti-eraser" aria-hidden="true"></i><span>Clear</span></button>
                </div>
                <div class="mt-3">
                    <label class="form-label small fw-bold text-muted" for="saleRemarks">Remarks</label>
                    <textarea id="saleRemarks" name="remarks" class="form-control form-control-sm" rows="2" placeholder="Optional sale notes"></textarea>
                </div>
                <div class="mt-3 text-end">
                    <button class="btn btn-success fw-semibold px-4" id="completeSale" disabled>
                        <i class="ti ti-printer me-1" aria-hidden="true"></i>Complete Sale &amp; Issue OR
                    </button>
                </div>
            </section>
        </div>
    </div>
</form>

<!-- My Recent School Sales -->
<section class="accounting-panel mb-4" aria-labelledby="recentSalesHeading">
    <div class="accounting-panel__heading flex-wrap">
        <div>
            <h2 id="recentSalesHeading" class="mb-0"><i class="ti ti-receipt text-primary me-1" aria-hidden="true"></i>My Recent School Sales</h2>
            <p class="mb-0">Only completed cash transactions processed by your account.</p>
        </div>
        <span class="mgr-status-pill is-neutral"><?= number_format(count($recentSales)) ?> recent</span>
    </div>

    <?php if ($salesHistoryUnavailable): ?>
        <div class="mgr-modal-empty">
            <span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
            <h3>Recent Sales Temporarily Unavailable</h3>
            <p>Unable to load your recent school sales right now. You can still process new cash sales above.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive mgr-desktop-table">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>OR #</th>
                        <th>Student</th>
                        <th>Items</th>
                        <th>Date</th>
                        <th class="text-end">Total</th>
                        <th class="text-end">Receipt</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($recentSales): foreach ($recentSales as $sale):
                        $saleNet = (string) ($sale['net_total'] ?? $sale['total_amount'] ?? '0.00');
                        $saleRefunded = (string) ($sale['refunded_total'] ?? '0.00');
                        $saleRefundedCents = PaymentMoney::signedCentavosFromDecimal($saleRefunded);
                        $saleStatus = (string) ($sale['net_status'] ?? 'Completed');
                        $saleStatusTone = match ($saleStatus) {
                            'Voided / Refunded' => 'is-danger',
                            'Partially Refunded' => 'is-warning',
                            default => 'is-success',
                        };
                    ?>
                        <tr>
                            <td class="fw-bold text-primary mgr-tabular">
                                <?= htmlspecialchars($sale['receipt_number']) ?>
                                <?php if ($saleRefundedCents > 0): ?><span class="mgr-status-pill <?= $saleStatusTone ?> d-block mt-1"><?= htmlspecialchars($saleStatus) ?></span><?php endif; ?>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= htmlspecialchars($sale['full_name']) ?></div>
                                <small class="text-muted mgr-tabular"><?= htmlspecialchars($sale['student_number']) ?></small>
                            </td>
                            <td class="small"><?= htmlspecialchars($sale['items']) ?></td>
                            <td class="small mgr-tabular"><?= htmlspecialchars($sale['sold_at']) ?></td>
                            <td class="text-end fw-semibold mgr-tabular">
                                <?= htmlspecialchars(PaymentMoney::formatPeso($saleNet, true), ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($saleRefundedCents > 0): ?><small class="d-block text-muted fw-normal">Gross <?= htmlspecialchars(PaymentMoney::formatPeso((string) $sale['total_amount']), ENT_QUOTES, 'UTF-8') ?> · −<?= htmlspecialchars(PaymentMoney::formatPeso($saleRefunded), ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?>
                            </td>
                            <td class="text-end">
                                <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="print-receipt.php?cash_sale_id=<?= (int) $sale['cash_sale_id'] ?>" title="Print receipt" aria-label="Print receipt">
                                    <i class="ti ti-printer" aria-hidden="true"></i>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; else: ?>
                        <tr>
                            <td colspan="6">
                                <div class="mgr-modal-empty">
                                    <span class="mgr-modal-empty__icon"><i class="ti ti-shopping-bag-x" aria-hidden="true"></i></span>
                                    <h3>No School Sales Yet</h3>
                                    <p>Completed school item sales you process will appear here.</p>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div id="recentSalesMobile" class="mgr-mobile-cards" aria-label="My recent school sales mobile list">
            <?php if ($recentSales): foreach ($recentSales as $sale):
                $saleNet = (string) ($sale['net_total'] ?? $sale['total_amount'] ?? '0.00');
                $saleRefunded = (string) ($sale['refunded_total'] ?? '0.00');
                $saleRefundedCents = PaymentMoney::signedCentavosFromDecimal($saleRefunded);
                $saleStatus = (string) ($sale['net_status'] ?? 'Completed');
                $saleStatusTone = match ($saleStatus) {
                    'Voided / Refunded' => 'is-danger',
                    'Partially Refunded' => 'is-warning',
                    default => 'is-success',
                };
            ?>
                <div class="mgr-mobile-card">
                    <div class="mgr-mobile-card__row">
                        <strong class="text-primary mgr-tabular"><?= htmlspecialchars($sale['receipt_number']) ?></strong>
                        <strong class="mgr-tabular"><?= htmlspecialchars(PaymentMoney::formatPeso($saleNet, true), ENT_QUOTES, 'UTF-8') ?></strong>
                    </div>
                    <div class="fw-semibold mt-1"><?= htmlspecialchars($sale['full_name']) ?> <small class="text-muted mgr-tabular">(<?= htmlspecialchars($sale['student_number']) ?>)</small></div>
                    <div class="mgr-mobile-card__meta"><?= htmlspecialchars($sale['items']) ?> · <?= htmlspecialchars($sale['sold_at']) ?><?php if ($saleRefundedCents > 0): ?> · Refunded −<?= htmlspecialchars(PaymentMoney::formatPeso($saleRefunded), ENT_QUOTES, 'UTF-8') ?><?php endif; ?></div>
                    <div class="mgr-mobile-card__row mt-2">
                        <span class="mgr-status-pill <?= $saleStatusTone ?>"><?= htmlspecialchars($saleStatus) ?></span>
                        <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="print-receipt.php?cash_sale_id=<?= (int) $sale['cash_sale_id'] ?>">
                            <i class="ti ti-printer me-1" aria-hidden="true"></i>Receipt
                        </a>
                    </div>
                </div>
            <?php endforeach; else: ?>
                <div class="mgr-modal-empty">
                    <span class="mgr-modal-empty__icon"><i class="ti ti-shopping-bag-x" aria-hidden="true"></i></span>
                    <h3>No School Sales Yet</h3>
                    <p>Completed school item sales you process will appear here.</p>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<!-- Daily Cash Closing & Return/Damage Inspection -->
<div id="cashierSchoolSalesClosingApp"
    data-closing-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sales-daily-closing.php', ENT_QUOTES, 'UTF-8') ?>"
    data-inventory-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/school-sales-inventory.php', ENT_QUOTES, 'UTF-8') ?>"
    data-voids-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sale-voids.php', ENT_QUOTES, 'UTF-8') ?>"
    data-csrf="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <div class="row g-4">
        <div class="col-12 col-xl-7">
            <section class="accounting-panel h-100" aria-labelledby="ssClosingHeading">
                <div class="accounting-panel__heading">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <h2 id="ssClosingHeading" class="mb-0">Daily Cash Closing</h2>
                            <span class="mgr-code-pill">SS-BR-11 · Cash-Only</span>
                        </div>
                        <p class="mb-0">Expected Cash = Opening Cash + Cash Sales &minus; Approved Refunds. Independent Accounting Officer verification follows submission.</p>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-4"><label class="form-label small fw-bold text-muted mb-1" for="ssOpenDate">Business Date</label><input id="ssOpenDate" class="form-control form-control-sm" type="date" value="<?= htmlspecialchars((new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>"></div>
                    <div class="col-md-4"><label class="form-label small fw-bold text-muted mb-1" for="ssOpenCash">Opening Cash (₱)</label><input id="ssOpenCash" class="form-control form-control-sm mgr-tabular" type="text" value="0.00"></div>
                    <div class="col-md-4 d-flex align-items-end"><button type="button" id="ssBtnOpenShift" class="btn btn-sm btn-outline-primary w-100 fw-semibold"><i class="ti ti-lock-open" aria-hidden="true"></i><span>Open Daily Shift</span></button></div>
                </div>

                <div class="mgr-drawer-section mb-3">
                    <div id="ssLiveClosingPreview" class="row g-2 mb-3 pb-2 border-bottom small">
                        <div class="col-6 col-md-4">
                            <div class="text-muted">Opening Cash</div>
                            <div id="ssPrevOpening" class="fw-semibold mgr-tabular">₱0.00</div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="text-muted">Live Cash Sales</div>
                            <div id="ssPrevSales" class="fw-semibold mgr-tabular">₱0.00</div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="text-muted">Approved Voids</div>
                            <div id="ssPrevRefunds" class="fw-semibold mgr-tabular">₱0.00</div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="text-muted">Live Expected Cash</div>
                            <div id="ssPrevExpected" class="fw-bold text-primary mgr-tabular">₱0.00</div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="text-muted">Counted Actual Cash</div>
                            <div id="ssPrevActual" class="fw-semibold mgr-tabular">—</div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="text-muted">Live Variance</div>
                            <div id="ssPrevVariance"><span class="mgr-status-pill is-neutral">Select open shift</span></div>
                        </div>
                    </div>

                    <div class="row g-2 align-items-end">
                        <div class="col-sm-6 col-md-3"><label class="form-label small fw-bold text-muted mb-1" for="ssCloseShiftId">Closing ID</label><input id="ssCloseShiftId" class="form-control form-control-sm mgr-tabular" type="number" min="1" placeholder="Select below"></div>
                        <div class="col-sm-6 col-md-3"><label class="form-label small fw-bold text-muted mb-1" for="ssCloseActualCash">Actual Counted (₱)</label><input id="ssCloseActualCash" class="form-control form-control-sm mgr-tabular" type="text" placeholder="0.00"></div>
                        <div class="col-md-6"><label class="form-label small fw-bold text-muted mb-1" for="ssCloseRemarks">Remarks</label><input id="ssCloseRemarks" class="form-control form-control-sm" type="text" placeholder="Optional count notes"><div id="ssCloseRemarksHint" class="small text-warning fw-semibold mt-1 d-none">Variance detected — remarks required before closing</div></div>
                        <div class="col-12 d-flex justify-content-end mt-2"><button type="button" id="ssBtnSubmitClosing" class="btn btn-sm btn-primary fw-semibold px-3"><i class="ti ti-send" aria-hidden="true"></i><span>Submit Daily Closing</span></button></div>
                    </div>

                    <details id="ssDenomCounterWrap" class="mt-3 pt-2 border-top">
                        <summary class="small fw-semibold text-primary" style="cursor:pointer">
                            <i class="ti ti-calculator me-1" aria-hidden="true"></i>Cash Drawer Denomination Counter (PHP Bills &amp; Coins)
                        </summary>
                        <div class="row g-2 mt-2">
                            <?php
                            $phpDenoms = [
                                ['label' => '₱1,000', 'cents' => '100000'],
                                ['label' => '₱500', 'cents' => '50000'],
                                ['label' => '₱200', 'cents' => '20000'],
                                ['label' => '₱100', 'cents' => '10000'],
                                ['label' => '₱50', 'cents' => '5000'],
                                ['label' => '₱20', 'cents' => '2000'],
                                ['label' => '₱10', 'cents' => '1000'],
                                ['label' => '₱5', 'cents' => '500'],
                                ['label' => '₱1', 'cents' => '100'],
                                ['label' => '₱0.25', 'cents' => '25'],
                            ];
                            foreach ($phpDenoms as $d):
                            ?>
                            <div class="col-6 col-sm-4 col-md-3">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text fw-semibold mgr-tabular" style="min-width:62px"><?= htmlspecialchars($d['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <input type="number" min="0" step="1" class="form-control form-control-sm mgr-tabular ss-denom-input" data-denom-cents="<?= htmlspecialchars($d['cents'], ENT_QUOTES, 'UTF-8') ?>" placeholder="0" aria-label="Count of <?= htmlspecialchars($d['label'], ENT_QUOTES, 'UTF-8') ?>">
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2 pt-2 border-top">
                            <div class="small">Counted Total: <strong id="ssDenomTotal" class="mgr-tabular text-primary">₱0.00</strong></div>
                            <button type="button" id="ssBtnResetDenoms" class="btn btn-sm btn-outline-secondary"><i class="ti ti-rotate-2" aria-hidden="true"></i><span>Reset Counts</span></button>
                        </div>
                    </details>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Shift</th>
                                <th class="text-end">Opening</th>
                                <th class="text-end">Expected</th>
                                <th class="text-end">Actual</th>
                                <th class="text-end">Variance</th>
                                <th>Status</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody id="ssCashierClosingsBody">
                            <tr><td colspan="7" class="text-muted small py-3">Loading shifts…</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="col-12 col-xl-5">
            <section class="accounting-panel h-100" aria-labelledby="ssDamageReturnHeading">
                <div class="accounting-panel__heading">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <h2 id="ssDamageReturnHeading" class="mb-0">Damage &amp; Return Inspection</h2>
                            <span class="mgr-code-pill">SS-BR-06 / SS-BR-10</span>
                        </div>
                        <p class="mb-0">Log damaged stock or complete mandatory physical inspection after a Manager-approved void.</p>
                    </div>
                </div>

                <div class="mgr-drawer-section mb-3">
                    <div class="mgr-drawer-section__title">Report Damaged / Discrepant Stock</div>
                    <div class="row g-2 align-items-end">
                        <div class="col-6 col-sm-4"><label class="form-label small fw-bold text-muted mb-1" for="ssDmgVariantId">Variant ID</label><input id="ssDmgVariantId" class="form-control form-control-sm" type="number" min="1" placeholder="e.g. 12" aria-label="Damaged variant ID"></div>
                        <div class="col-6 col-sm-3"><label class="form-label small fw-bold text-muted mb-1" for="ssDmgQty">Qty</label><input id="ssDmgQty" class="form-control form-control-sm" type="number" min="1" placeholder="1" aria-label="Damaged quantity"></div>
                        <div class="col-12 col-sm-5"><button type="button" id="ssBtnReportDamage" class="btn btn-sm btn-outline-danger w-100 fw-semibold"><i class="ti ti-alert-triangle" aria-hidden="true"></i><span>Log Damage</span></button></div>
                        <div class="col-12"><label class="form-label small fw-bold text-muted mb-1" for="ssDmgReason">Reason</label><input id="ssDmgReason" class="form-control form-control-sm" type="text" placeholder="Documented damage/discrepancy reason" aria-label="Damage reason"></div>
                    </div>
                </div>

                <div class="mgr-drawer-section mb-0">
                    <div class="mgr-drawer-section__title">Physical Return Inspection (Post-Approved Void)</div>
                    <div class="row g-2 align-items-end">
                        <div class="col-12">
                            <label class="form-label small fw-bold text-muted mb-1" for="ssRetVoidPicker">Executed Void Picker (Auto-Fill)</label>
                            <select id="ssRetVoidPicker" class="form-select form-select-sm" aria-label="Select uninspected executed void">
                                <option value="">Loading uninspected voids…</option>
                            </select>
                        </div>
                        <div class="col-4"><label class="form-label small fw-bold text-muted mb-1" for="ssRetVoidId">Void ID</label><input id="ssRetVoidId" class="form-control form-control-sm" type="number" min="1" placeholder="Void ID" aria-label="Void request ID"></div>
                        <div class="col-4"><label class="form-label small fw-bold text-muted mb-1" for="ssRetVariantId">Variant ID</label><input id="ssRetVariantId" class="form-control form-control-sm" type="number" min="1" placeholder="Variant ID" aria-label="Return variant ID"></div>
                        <div class="col-4"><label class="form-label small fw-bold text-muted mb-1" for="ssRetQty">Qty</label><input id="ssRetQty" class="form-control form-control-sm" type="number" min="1" placeholder="Qty" aria-label="Return quantity"></div>
                        <div class="col-sm-6"><label class="form-label small fw-bold text-muted mb-1" for="ssRetResult">Inspection Result</label><select id="ssRetResult" class="form-select form-select-sm" aria-label="Inspection result"><option value="RESELLABLE">RESELLABLE (Restock)</option><option value="DAMAGED_NON_RESELLABLE">Damaged / Non-Resellable (No Restock)</option></select></div>
                        <div class="col-sm-6"><button type="button" id="ssBtnInspectReturn" class="btn btn-sm btn-outline-primary w-100 fw-semibold"><i class="ti ti-clipboard-check" aria-hidden="true"></i><span>Record Inspection</span></button></div>
                        <div class="col-12"><label class="form-label small fw-bold text-muted mb-1" for="ssRetNotes">Inspection Notes</label><input id="ssRetNotes" class="form-control form-control-sm" type="text" placeholder="Mandatory physical condition inspection notes" aria-label="Physical condition inspection notes"></div>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-closing-workspace.js?v=7"></script>
<script>
(() => {
    const moneyFmt = window.SMS2MoneyFormat;
    const findBtn = document.getElementById('findSaleStudent');
    const studentInput = document.getElementById('saleStudentNumber');
    const studentId = document.getElementById('saleStudentId');
    const studentName = document.getElementById('saleStudentName');
    const studentMeta = document.getElementById('saleStudentMeta');
    const studentInfo = document.getElementById('saleStudentInfo');
    const saleTotal = document.getElementById('saleTotal');
    const saleItems = document.getElementById('saleItemsJson');
    const saleCash = document.getElementById('saleCash');
    const saleChange = document.getElementById('saleChange');
    const completeSale = document.getElementById('completeSale');
    const catalogState = document.getElementById('catalogState');
    const catalogItems = document.getElementById('catalogItems');
    const catalogRows = document.getElementById('catalogRows');
    const catalogMobile = document.getElementById('catalogMobile');
    const catalogSearch = document.getElementById('catalogSearch');
    const quickTenderBar = document.getElementById('saleQuickTenderBar');

    const esc = (value) => String(value ?? '').replace(/[&<>'"]/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[ch]));
    const notify = (type, title, msg) => {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: type === 'danger' ? 'error' : type, title: title, message: msg });
        }
    };
    const fmtPrice = (val) => moneyFmt ? moneyFmt.formatDecimal(String(val ?? '0.00')) : String(val ?? '0.00');
    const centsToInputDecimal = (cents) => {
        const neg = cents < 0n;
        const abs = neg ? -cents : cents;
        return (neg ? '-' : '') + (abs / 100n).toString() + '.' + (abs % 100n).toString().padStart(2, '0');
    };
    const variantCart = new Map();
    const knownVariants = new Map();
    let currentTotalCents = 0n;
    let lastSearchQuery = '';

    function stockBadgeHtml(inv) {
        if (!inv || !inv.tracked) {
            return '<span class="mgr-status-pill is-neutral">Available</span>';
        }
        const status = String(inv.stock_status || '');
        const qty = parseInt(inv.available_qty, 10) || 0;
        if (status === 'OUT_OF_STOCK' || qty <= 0) {
            return '<span class="mgr-status-pill is-danger">Out of Stock</span>';
        }
        if (status === 'LOW_STOCK') {
            return '<span class="mgr-status-pill is-warning">Low Stock: ' + qty + '</span>';
        }
        return '<span class="mgr-status-pill is-success">In Stock: ' + qty + '</span>';
    }

    function syncQuantity(variantId, priceStr, val, maxLimit) {
        const cap = Math.max(0, Math.min(100, parseInt(maxLimit, 10) >= 0 ? parseInt(maxLimit, 10) : 100));
        const cleanQty = Math.max(0, Math.min(cap, parseInt(val, 10) || 0));
        if (cleanQty > 0) {
            variantCart.set(variantId, { qty: cleanQty, priceStr: String(priceStr ?? '0.00') });
        } else {
            variantCart.delete(variantId);
        }
        document.querySelectorAll('.sale-quantity[data-id="' + variantId + '"]').forEach((el) => {
            if (String(el.value) !== String(cleanQty)) el.value = String(cleanQty);
        });
        calc();
    }

    function calc() {
        let totalCents = 0n;
        const items = [];
        variantCart.forEach((entry, vid) => {
            if (entry.qty > 0) {
                const unitCents = moneyFmt ? (moneyFmt.toCentavos(entry.priceStr) ?? 0n) : 0n;
                totalCents += BigInt(entry.qty) * unitCents;
                items.push({ sale_variant_id: vid, quantity: entry.qty });
            }
        });
        currentTotalCents = totalCents;
        saleTotal.value = moneyFmt ? moneyFmt.formatCentavos(totalCents) : '0.00';
        saleItems.value = JSON.stringify(items);
        const cashCents = moneyFmt ? (moneyFmt.toCentavos(saleCash.value.trim()) ?? 0n) : 0n;
        const changeCents = cashCents > totalCents ? (cashCents - totalCents) : 0n;
        saleChange.value = moneyFmt ? moneyFmt.formatCentavos(changeCents) : '0.00';
        completeSale.disabled = !(studentId.value && items.length > 0 && totalCents > 0n && cashCents >= totalCents);
    }

    async function loadCatalog() {
        catalogState.className = 'small text-muted mb-0';
        catalogState.textContent = 'Loading eligible school items…';
        catalogState.classList.remove('d-none');
        catalogItems.classList.add('d-none');
        catalogRows.innerHTML = '';
        if (catalogMobile) catalogMobile.innerHTML = '';
        const q = catalogSearch.value.trim();
        lastSearchQuery = q;
        const url = '../../api/cashier-school-sales-catalog.php?action=items&per_page=100&student_id=' + encodeURIComponent(studentId.value) + '&q=' + encodeURIComponent(q);
        try {
            const r = await fetch(url, { credentials: 'same-origin' });
            const d = await r.json();
            if (!r.ok || !d.ok) throw new Error(d.message || 'Unable to load school items.');
            const items = d.data.items || [];
            if (q === '') knownVariants.clear();
            let count = 0;
            for (const item of items) {
                for (const variant of item.variants || []) {
                    count++;
                    const vid = parseInt(variant.variant_id, 10) || 0;
                    const priceStr = String(variant.current_price.amount ?? '0.00');
                    const inv = variant.inventory || { tracked: false, available_qty: null, low_stock_threshold: null, stock_status: 'UNTRACKED' };
                    const tracked = Boolean(inv.tracked);
                    const availQty = tracked ? Math.max(0, parseInt(inv.available_qty, 10) || 0) : null;
                    const isOut = tracked && (availQty <= 0 || inv.stock_status === 'OUT_OF_STOCK');
                    const maxQty = tracked ? Math.min(100, availQty) : 100;
                    let savedQty = variantCart.get(vid)?.qty || 0;
                    if (isOut) {
                        savedQty = 0;
                        variantCart.delete(vid);
                    } else if (savedQty > maxQty) {
                        savedQty = maxQty;
                        variantCart.set(vid, { qty: savedQty, priceStr: priceStr });
                    }
                    knownVariants.set(vid, {
                        variantId: vid,
                        itemName: String(item.item_name ?? ''),
                        variantName: String(variant.variant_name ?? ''),
                        sku: String(variant.sku ?? '').trim(),
                        variantCode: String(variant.variant_code ?? '').trim(),
                        priceStr: priceStr,
                        tracked: tracked,
                        availableQty: availQty,
                        stockStatus: String(inv.stock_status ?? 'UNTRACKED'),
                        maxQty: maxQty,
                        isOut: isOut
                    });
                    const codeTag = variant.sku ? ' · SKU: ' + esc(variant.sku) : (variant.variant_code ? ' · ' + esc(variant.variant_code) : '');
                    const disabledAttr = isOut ? ' disabled title="Out of stock"' : '';
                    const row = document.createElement('tr');
                    row.innerHTML = '<td><span class="mgr-status-pill is-neutral">' + esc(item.category.category_name) + '</span></td>'
                        + '<td><strong>' + esc(item.item_name) + '</strong><small class="d-block text-muted">' + esc(variant.variant_name) + (variant.size_label ? ' · ' + esc(variant.size_label) : '') + codeTag + '</small></td>'
                        + '<td>' + stockBadgeHtml(inv) + '</td>'
                        + '<td class="text-end fw-semibold mgr-tabular">₱ ' + esc(fmtPrice(priceStr)) + '</td>'
                        + '<td><input class="form-control form-control-sm sale-quantity mgr-tabular" type="number" min="0" max="' + maxQty + '" value="' + savedQty + '" data-id="' + vid + '" data-price="' + esc(priceStr) + '" data-max="' + maxQty + '"' + disabledAttr + ' aria-label="Quantity for ' + esc(item.item_name) + ' ' + esc(variant.variant_name) + '"></td>';
                    catalogRows.appendChild(row);

                    if (catalogMobile) {
                        const card = document.createElement('div');
                        card.className = 'mgr-mobile-card';
                        card.innerHTML = '<div class="mgr-mobile-card__row"><strong>' + esc(item.item_name) + '</strong><span class="mgr-status-pill is-neutral">' + esc(item.category.category_name) + '</span></div>'
                            + '<div class="mgr-mobile-card__meta">' + esc(variant.variant_name) + (variant.size_label ? ' · ' + esc(variant.size_label) : '') + codeTag + '</div>'
                            + '<div class="mt-1">' + stockBadgeHtml(inv) + '</div>'
                            + '<div class="mgr-mobile-card__row mt-2"><strong class="mgr-tabular">₱ ' + esc(fmtPrice(priceStr)) + '</strong>'
                            + '<input class="form-control form-control-sm sale-quantity mgr-tabular" style="width:92px" type="number" min="0" max="' + maxQty + '" value="' + savedQty + '" data-id="' + vid + '" data-price="' + esc(priceStr) + '" data-max="' + maxQty + '"' + disabledAttr + ' aria-label="Mobile quantity for ' + esc(item.item_name) + '"></div>';
                        catalogMobile.appendChild(card);
                    }
                }
            }
            if (!count) {
                catalogState.className = 'small text-warning mb-0';
                catalogState.textContent = 'No approved school items are available for this student. Accounting must activate an item, variant, price, and applicability first.';
                return;
            }
            catalogState.classList.add('d-none');
            catalogItems.classList.remove('d-none');
            document.querySelectorAll('.sale-quantity').forEach((input) => {
                input.addEventListener('input', () => syncQuantity(parseInt(input.dataset.id, 10) || 0, input.dataset.price, input.value, input.dataset.max));
            });
            calc();
        } catch (error) {
            catalogState.className = 'small text-danger mb-0';
            catalogState.textContent = error.message;
            notify('error', 'School Items Catalog', error.message);
        }
    }

    findBtn.onclick = async () => {
        const n = studentInput.value.trim();
        if (!n) return;
        findBtn.disabled = true;
        variantCart.clear();
        knownVariants.clear();
        try {
            const r = await fetch('../../api/fetch_cash_sale_student.php?student_number=' + encodeURIComponent(n), { credentials: 'same-origin' });
            const d = await r.json();
            if (!r.ok || !d.success) throw new Error(d.message || 'Student lookup failed.');
            studentId.value = d.student_id;
            studentName.textContent = d.name + ' (' + d.student_number + ')';
            studentMeta.textContent = d.course_year;
            studentInfo.classList.remove('d-none');
            catalogSearch.disabled = false;
            await loadCatalog();
        } catch (error) {
            studentId.value = '';
            studentInfo.classList.add('d-none');
            catalogState.className = 'small text-danger mb-0';
            catalogState.textContent = error.message;
            catalogState.classList.remove('d-none');
            catalogItems.classList.add('d-none');
            notify('warning', 'Student Lookup', error.message);
        } finally {
            findBtn.disabled = false;
            calc();
        }
    };

    let searchTimer;
    catalogSearch.addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(loadCatalog, 250); });
    catalogSearch.addEventListener('keydown', (ev) => {
        if (ev.key !== 'Enter') return;
        ev.preventDefault();
        clearTimeout(searchTimer);
        const rawQuery = catalogSearch.value.trim();
        if (!rawQuery) return;
        const needle = rawQuery.toLowerCase();
        let matched = null;
        for (const v of knownVariants.values()) {
            if ((v.sku && v.sku.toLowerCase() === needle) || (v.variantCode && v.variantCode.toLowerCase() === needle)) {
                matched = v;
                break;
            }
        }
        if (!matched) {
            loadCatalog();
            return;
        }
        if (matched.isOut || matched.maxQty <= 0) {
            notify('warning', 'Out of Stock', matched.itemName + ' (' + matched.variantName + ') is currently out of stock.');
            return;
        }
        const curQty = variantCart.get(matched.variantId)?.qty || 0;
        if (curQty < matched.maxQty) {
            const nextQty = curQty + 1;
            syncQuantity(matched.variantId, matched.priceStr, nextQty, matched.maxQty);
            catalogSearch.value = '';
            if (lastSearchQuery !== '') loadCatalog();
            notify('success', 'Added to Cart', matched.itemName + ' (' + matched.variantName + ') ×' + nextQty + '.');
        } else {
            notify('warning', 'Stock Limit Reached', matched.itemName + ' (' + matched.variantName + ') has reached its available limit of ' + matched.maxQty + '.');
        }
    });

    if (quickTenderBar) {
        quickTenderBar.querySelectorAll('[data-quick-tender]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const mode = String(btn.dataset.quickTender || '');
                if (mode === 'clear') {
                    saleCash.value = '';
                    calc();
                    return;
                }
                if (mode === 'exact') {
                    saleCash.value = currentTotalCents > 0n ? centsToInputDecimal(currentTotalCents) : '';
                    calc();
                    return;
                }
                if (/^\d+$/.test(mode)) {
                    const addCents = BigInt(mode);
                    const curCents = moneyFmt ? (moneyFmt.toCentavos(saleCash.value.trim()) ?? 0n) : 0n;
                    saleCash.value = centsToInputDecimal(curCents + addCents);
                    calc();
                }
            });
        });
    }

    saleCash.addEventListener('input', calc);
    const prefillStudent = new URLSearchParams(window.location.search).get('student_number');
    if (prefillStudent) { studentInput.value = prefillStudent; findBtn.click(); }
})();
</script>
