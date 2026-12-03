<?php
/** B8 tests: private attachments, PDF generation, ledger lifecycle and reconciled history totals. */
declare(strict_types=1);
require_once __DIR__ . '/../app/certificates_lib.php';
require_once __DIR__ . '/../app/attachments_lib.php';

function run_b8(array $S, string $base): void
{
    $clk = $S['clerk']; $sec = $S['secretary']; $cap = $S['captain']; $adm = $S['admin'];
    $tmp = tempnam(sys_get_temp_dir(), 'birms-b8-pdf');
    if ($tmp === false) { record('B8-00', 'Temporary PDF fixture could not be created; dependent attachment/PDF checks cannot run', false, 'tempnam() returned false'); return; }
    file_put_contents($tmp, "%PDF-1.4\n1 0 obj <<>> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    $paidIssuanceId = null;
    $signatureFixture = null;

    $cleanup = static function () use ($tmp): void {
        $fileRows = db_all("SELECT da.storage_path FROM document_attachments da
            LEFT JOIN visitor_log vl ON vl.visit_id = da.visit_id
            LEFT JOIN document_requests dr ON dr.request_id = da.request_id
            WHERE (vl.visitor_name LIKE 'ZZB %' OR vl.purpose LIKE 'ZZ-B8%') OR dr.purpose LIKE 'ZZ-B8%'");
        foreach ($fileRows as $row) { @unlink(APP_ROOT . '/' . ltrim((string) $row['storage_path'], '/\\')); }
        db_exec("DELETE FROM request_status_history WHERE request_id IN (SELECT request_id FROM document_requests WHERE purpose LIKE 'ZZ-B8%')");
        db_exec("DELETE FROM cash_collection_ledger WHERE issuance_id IN (SELECT issuance_id FROM issuances WHERE resident_name LIKE '%ZZTestB8%')");
        db_exec("DELETE FROM issuances WHERE resident_name LIKE '%ZZTestB8%'");
        db_exec("DELETE FROM document_attachments WHERE visit_id IN (SELECT visit_id FROM visitor_log WHERE (visitor_name LIKE 'ZZB %' OR purpose LIKE 'ZZ-B8%')) OR request_id IN (SELECT request_id FROM document_requests WHERE purpose LIKE 'ZZ-B8%')");
        db_exec("DELETE FROM document_requests WHERE purpose LIKE 'ZZ-B8%'");
        db_exec("DELETE FROM visitor_log WHERE (visitor_name LIKE 'ZZB %' OR purpose LIKE 'ZZ-B8%')");
        db_exec("DELETE FROM residents WHERE last_name = 'ZZTestB8'");
        db_exec("DELETE FROM households WHERE household_code LIKE 'ZZTEST-B8%'");
        db_exec("DELETE FROM document_types WHERE name LIKE 'ZZ-B8%'");
        db_exec("DELETE FROM lookups WHERE label = 'ZZ-B8 Purok'");
        db_exec("DELETE FROM login_failures WHERE username = 'zz_test_clerk_stranger'");
        db_exec("DELETE FROM users WHERE username = 'zz_test_clerk_stranger'");
    };

    try {
        // Remove residue from an interrupted run, scoped only to the reserved ZZ-B8 fixture names.
        $cleanup();
        $signatureFixture = fx_upload_chairman_signature($adm);
        record('B8-15', 'Admin uploads a valid private Chairman JPG before document issuance',
            $signatureFixture['response']['status'] === 302 && is_string($signatureFixture['current']) && $signatureFixture['current'] !== '');

        $visitorBefore = (int) db_val('SELECT COUNT(*) FROM visitor_log');
        $visitorRoute = $clk->get('/visitors/index.php');
        record('B8-1', 'The old visitor logbook route is retired and redirects to the queue console',
            $visitorRoute['status'] === 302 && str_contains((string) $visitorRoute['location'], 'queue/index.php'));

        $visitorUpload = $clk->upload('/visitors/index.php', [
            '_csrf' => $clk->token('/visitors/index.php'), 'visitor_name' => 'ZZB Visitor',
            'purpose' => 'Legacy visitor attachment must not be stored',
        ], 'attachment', $tmp, 'ZZ-B8 identity.pdf');
        record('B8-2', 'Posting an attachment to the retired visitor route cannot create a visitor or attachment record',
            $visitorUpload['status'] === 302
            && (int) db_val('SELECT COUNT(*) FROM visitor_log') === $visitorBefore
            && (int) db_val('SELECT COUNT(*) FROM document_attachments WHERE visit_id IS NOT NULL') === 0);

        $invalidVisitorUpload = $clk->upload('/visitors/index.php', [
            '_csrf' => $clk->token('/visitors/index.php'), 'visitor_name' => 'ZZB Invalid Upload',
            'purpose' => 'Legacy visitor upload must not be stored',
        ], 'attachment', $tmp, 'not-allowed.txt', 'text/plain');
        record('B8-3', 'The retired visitor route ignores all upload types and creates no visitor record',
            $invalidVisitorUpload['status'] === 302
            && (int) db_val("SELECT COUNT(*) FROM visitor_log WHERE visitor_name LIKE 'ZZB %'") === 0);

        db_exec(
            'INSERT INTO visitor_log (visited_at, visitor_name, purpose) VALUES (NOW(), ?, ?)',
            ['ZZB Legacy Request Source', 'ZZ-B8 retired visitor request source']
        );
        $legacyVisitId = (int) db()->lastInsertId();
        $legacyVisitRequestForm = $clk->get('/requests/form.php?visit=' . $legacyVisitId);
        record(
            'B8-18',
            'A retired visitor-log record cannot prefill or link a new document request',
            $legacyVisitRequestForm['status'] === 200
            && !str_contains($legacyVisitRequestForm['body'], 'ZZB Legacy Request Source')
            && !str_contains($legacyVisitRequestForm['body'], 'name="visit_id"')
        );

        db_exec("INSERT IGNORE INTO lookups (list_key, label, sort_order) VALUES ('purok', 'ZZ-B8 Purok', 9998)");
        $purokId = (int) db_val("SELECT lookup_id FROM lookups WHERE list_key = 'purok' AND label = 'ZZ-B8 Purok'");
        $householdCode = 'ZZTEST-B8-' . substr(md5((string) microtime(true)), 0, 6);
        db_exec('INSERT INTO households (household_code, purok_id, street_address) VALUES (?, ?, ?)', [$householdCode, $purokId, 'ZZ-B8 Test Street']);
        $householdId = (int) db()->lastInsertId();
        db_exec("INSERT INTO residents (household_id, last_name, first_name, middle_name, birthdate, sex, civil_status, archived_at)
                 VALUES (?, 'ZZTestB8', 'Test', 'Upload', '1999-04-21', 'Male', 'Single', NULL)", [$householdId]);
        $residentId = (int) db()->lastInsertId();

        db_exec("INSERT INTO document_types (name, fee_amount, template_body, is_active, sort_order)
                 VALUES ('ZZ-B8 Free Certificate', '0.00', 'Draft certificate for {{full_name}}; purpose {{purpose}}.', 1, 9997)");
        $freeTypeId = (int) db()->lastInsertId();
        $requestForm = $clk->upload('/requests/form.php', [
            '_csrf' => $clk->token('/requests/form.php?resident=' . $residentId),
            'resident_id' => (string) $residentId,
            'type_id' => (string) $freeTypeId, 'purpose' => 'ZZ-B8 Supporting documents',
            'assigned_to' => '', 'requirements_status' => 'Not checked', 'requirements_note' => '',
            'fee_rule_id' => '', 'fee_quantity' => '1',
        ], 'attachment', $tmp, 'ZZ-B8 request-form.pdf');
        $requestId = null;
        if (preg_match('/[?&]id=(\\d+)/', (string) loc($requestForm), $m)) { $requestId = (int) $m[1]; }
        $requestAttachment = $requestId ? db_one('SELECT * FROM document_attachments WHERE request_id = ? LIMIT 1', [$requestId]) : null;
        $requestView = $requestId ? $clk->get('/requests/view.php?id=' . $requestId) : ['status' => 0, 'body' => ''];
        record('B8-4', 'Document request form uploads supporting documents and shows them in request details',
            $requestForm['status'] === 302 && $requestId !== null && $requestAttachment !== null
            && $requestView['status'] === 200 && str_contains($requestView['body'], 'ZZ-B8 request-form.pdf'));

        $rollbackRelative = 'storage/private_uploads/' . date('Y/m') . '/' . bin2hex(random_bytes(24)) . '.pdf';
        $rollbackAbsolute = APP_ROOT . '/' . $rollbackRelative;
        if (!is_dir(dirname($rollbackAbsolute))
            && !mkdir(dirname($rollbackAbsolute), 0750, true)
            && !is_dir(dirname($rollbackAbsolute))) {
            throw new RuntimeException('Could not create the B8 private attachment fixture folder.');
        }
        $rollbackBytes = "%PDF-1.4\\nB8 orphan rollback fixture\\n";
        if (file_put_contents($rollbackAbsolute, $rollbackBytes, LOCK_EX) !== strlen($rollbackBytes)) {
            throw new RuntimeException('Could not create the B8 orphan attachment fixture.');
        }
        attachment_delete_if_unreferenced($rollbackRelative);
        $orphanAttachmentRemoved = !is_file($rollbackAbsolute);
        if (is_file($rollbackAbsolute)) { @unlink($rollbackAbsolute); }

        $referencedAttachmentPreserved = false;
        $referencedRelative = 'storage/private_uploads/' . date('Y/m') . '/' . bin2hex(random_bytes(24)) . '.pdf';
        $referencedAbsolute = APP_ROOT . '/' . $referencedRelative;
        $referencedBytes = "%PDF-1.4\\nB8 referenced attachment fixture\\n";
        if ($requestId !== null
            && file_put_contents($referencedAbsolute, $referencedBytes, LOCK_EX) === strlen($referencedBytes)) {
            $referencedAttachmentId = null;
            try {
                db_exec(
                    'INSERT INTO document_attachments (request_id, original_name, storage_path, mime_type, byte_size, sha256, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, NULL)',
                    [$requestId, 'ZZ-B8 referenced cleanup fixture.pdf', $referencedRelative, 'application/pdf',
                        strlen($referencedBytes), hash('sha256', $referencedBytes)]
                );
                $referencedAttachmentId = (int) db()->lastInsertId();
                attachment_delete_if_unreferenced($referencedRelative);
                $referencedAttachmentPreserved = is_file($referencedAbsolute);
            } finally {
                if ($referencedAttachmentId !== null) {
                    db_exec('DELETE FROM document_attachments WHERE attachment_id = ?', [$referencedAttachmentId]);
                }
                if (is_file($referencedAbsolute)) { @unlink($referencedAbsolute); }
            }
        }
        record(
            'B8-21',
            'Rollback cleanup removes an unreferenced generated attachment but preserves any file still linked in the database',
            $orphanAttachmentRemoved && $referencedAttachmentPreserved
        );

        // A different Clerk must not gain access to a private request attachment by guessing its id.
        db_exec("DELETE FROM login_failures WHERE username = 'zz_test_clerk_stranger'");
        db_exec("DELETE FROM users WHERE username = 'zz_test_clerk_stranger'");
        db_exec("INSERT INTO users (username, password_hash, full_name, role, status, must_change_password)
                 VALUES (?, ?, ?, 'clerk', 'active', 0)",
            ['zz_test_clerk_stranger', password_hash(TP, PASSWORD_DEFAULT), 'Other Test Clerk']);
        $otherClerk = new Http($base);
        $otherLogin = $otherClerk->login('zz_test_clerk_stranger', TP);
        $ownerDownload = $requestAttachment
            ? $clk->get('/files/download.php?id=' . (int) $requestAttachment['attachment_id'])
            : ['status' => 0, 'headers' => [], 'body' => ''];
        $strangerDownload = $requestAttachment
            ? $otherClerk->get('/files/download.php?id=' . (int) $requestAttachment['attachment_id'])
            : ['status' => 0, 'headers' => [], 'body' => ''];

        $tamperedDownload = ['status' => 0, 'body' => 'Attachment upload failed.'];
        $integrityAudit = null;
        if ($requestAttachment !== null) {
            $attachmentId = (int) $requestAttachment['attachment_id'];
            $originalHash = (string) $requestAttachment['sha256'];
            try {
                db_exec(
                    'UPDATE document_attachments SET sha256 = ? WHERE attachment_id = ?',
                    [str_repeat('0', 64), $attachmentId]
                );
                $tamperedDownload = $clk->get('/files/download.php?id=' . $attachmentId);
            } finally {
                db_exec(
                    'UPDATE document_attachments SET sha256 = ? WHERE attachment_id = ?',
                    [$originalHash, $attachmentId]
                );
            }
            $integrityAudit = db_one(
                "SELECT audit_id FROM audit_log
                 WHERE action = 'attachment_integrity_failed' AND entity_type = 'attachment' AND entity_id = ?
                 ORDER BY audit_id DESC LIMIT 1",
                [$attachmentId]
            );
        }
        $strangerView = $requestId
            ? $otherClerk->get('/requests/view.php?id=' . $requestId)
            : ['status' => 0, 'body' => ''];
        $b84aOk = $otherLogin['status'] === 302
            && $ownerDownload['status'] === 200 && str_starts_with($ownerDownload['body'], '%PDF-')
            && $strangerDownload['status'] === 404
            && $strangerView['status'] === 404;
        $requestAccess = $requestId ? db_one('SELECT created_by, assigned_to FROM document_requests WHERE request_id = ?', [$requestId]) : null;
        record('B8-4a', 'Request attachment downloads are limited to the filing/assigned Clerk; retired visitor attachments are unavailable',
            $b84aOk,
            'login=' . $otherLogin['status'] . '; owner=' . $ownerDownload['status'] . '; stranger=' . $strangerDownload['status']
            . '; stranger-view=' . $strangerView['status']
            . '; request-created-by=' . (string) ($requestAccess['created_by'] ?? 'null')
            . '; request-assigned-to=' . (string) ($requestAccess['assigned_to'] ?? 'null'));
        record(
            'B8-16',
            'Private attachment downloads reject a mismatched stored checksum and write a security audit event',
            $requestAttachment !== null
            && $tamperedDownload['status'] === 410
            && $integrityAudit !== null
        );

        $legacyVisitorDownload = ['status' => 0, 'body' => 'Attachment fixture unavailable.'];
        if ($requestAttachment !== null) {
            db_exec(
                'INSERT INTO visitor_log (visited_at, visitor_name, purpose) VALUES (NOW(), ?, ?)',
                ['ZZB Legacy Visitor', 'ZZ-B8 retired visitor attachment']
            );
            $legacyVisitId = (int) db()->lastInsertId();
            db_exec(
                'INSERT INTO document_attachments
                 (visit_id, original_name, storage_path, mime_type, byte_size, sha256, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $legacyVisitId,
                    $requestAttachment['original_name'],
                    $requestAttachment['storage_path'],
                    $requestAttachment['mime_type'],
                    $requestAttachment['byte_size'],
                    $requestAttachment['sha256'],
                    $requestAttachment['uploaded_by'],
                ]
            );
            $legacyAttachmentId = (int) db()->lastInsertId();
            $legacyVisitorDownload = $clk->get('/files/download.php?id=' . $legacyAttachmentId);
        }
        record(
            'B8-17',
            'Legacy visitor-log attachments are not downloadable after the Visitor Logbook workflow is retired',
            $requestAttachment !== null && $legacyVisitorDownload['status'] === 404
        );

        $freePost = ['status' => 0, 'location' => null];
        $freeIssuanceId = null;
        if ($requestId !== null) {
            db_exec("UPDATE document_requests SET status = 'Ready', requirements_status = 'Complete' WHERE request_id = ?", [$requestId]);
            db_exec('UPDATE residents SET archived_at = NOW() WHERE resident_id = ?', [$residentId]);
            $archivedDraftRejected = false;
            try {
                certificate_draft_create($requestId);
            } catch (InvalidArgumentException $archivedDraftError) {
                $archivedDraftRejected = str_contains($archivedDraftError->getMessage(), 'archived');
            }
            $archivedDraftCount = (int) db_val('SELECT COUNT(*) FROM certificate_drafts WHERE request_id = ?', [$requestId]);
            db_exec('UPDATE residents SET archived_at = NULL WHERE resident_id = ?', [$residentId]);
            record(
                'B8-19',
                'Certificate draft generation refuses archived residents and creates no draft record',
                $archivedDraftRejected && $archivedDraftCount === 0
            );

            $freePost = $clk->post('/certificates/issue.php?request=' . $requestId, [
                '_csrf' => $clk->token('/certificates/issue.php?request=' . $requestId),
                'request_id' => (string) $requestId, 'or_number' => '',
            ]);
            if (preg_match('/[?&]id=(\\d+)/', (string) loc($freePost), $m)) { $freeIssuanceId = (int) $m[1]; }
        }
        $freeIssuance = $freeIssuanceId ? db_one('SELECT * FROM issuances WHERE issuance_id = ?', [$freeIssuanceId]) : null;
        // Staff is the role that issues and downloads certificates under the revised SRS.
        $pdf = $freeIssuanceId ? $clk->get('/certificates/pdf.php?id=' . $freeIssuanceId) : ['status' => 0, 'headers' => [], 'body' => ''];
        $b85Ok = $freePost['status'] === 302 && $freeIssuance !== null
            && (string) ($freeIssuance['chairman_signature_path'] ?? '') === (string) ($signatureFixture['current'] ?? '')
            && chairman_signature_path_to_absolute((string) ($freeIssuance['chairman_signature_path'] ?? '')) !== null
            && $pdf['status'] === 200 && str_starts_with($pdf['body'], '%PDF-')
            && strtolower((string) ($pdf['headers']['content-type'] ?? '')) === 'application/pdf'
            && str_contains($pdf['headers']['content-disposition'] ?? '', '.pdf');
        record('B8-5', 'Staff receives a server-generated PDF containing the per-issuance Chairman signature snapshot',
            $b85Ok,
            'issue=' . $freePost['status'] . '; saved=' . ($freeIssuance !== null ? 'yes' : 'no')
            . '; signature-snapshot=' . (string) ($freeIssuance['chairman_signature_path'] ?? 'missing')
            . '; pdf=' . $pdf['status'] . '; content-type=' . (string) ($pdf['headers']['content-type'] ?? 'none')
            . '; pdf-header=' . substr($pdf['body'], 0, 5));

        db_exec("INSERT INTO document_types (name, fee_amount, template_body, is_active, sort_order)
                 VALUES ('ZZ-B8 Paid Certificate', '25.00', 'Paid draft for {{full_name}}.', 1, 9998)");
        $paidTypeId = (int) db()->lastInsertId();
        $paidRef = 'ZZB8-' . substr(md5((string) microtime(true)), 0, 8);
        db_exec("INSERT INTO document_requests (reference_no, resident_id, type_id, purpose, status, requirements_status, requested_at)
                 VALUES (?, ?, ?, 'ZZ-B8 paid issuance', 'Ready', 'Complete', NOW())", [$paidRef, $residentId, $paidTypeId]);
        $paidRequestId = (int) db()->lastInsertId();
        $receipt = 'ZZB8OR-' . substr(md5((string) microtime(true)), 0, 8);
        $paidPost = $clk->post('/certificates/issue.php?request=' . $paidRequestId, [
            '_csrf' => $clk->token('/certificates/issue.php?request=' . $paidRequestId),
            'request_id' => (string) $paidRequestId, 'or_number' => $receipt, 'payment_method' => 'bank_transfer',
        ]);
        if (preg_match('/[?&]id=(\\d+)/', (string) loc($paidPost), $m)) { $paidIssuanceId = (int) $m[1]; }
        else { $paidIssuanceId = null; }
        $paidIssuance = $paidIssuanceId ? db_one('SELECT * FROM issuances WHERE issuance_id = ?', [$paidIssuanceId]) : null;
        $ledger = $paidIssuanceId ? db_one('SELECT * FROM cash_collection_ledger WHERE issuance_id = ?', [$paidIssuanceId]) : null;
        $staffId = (int) db_val("SELECT user_id FROM users WHERE username = 'zz_test_clerk'");
        record('B8-6', 'Paid issuance creates one pending ledger entry linked to issuance, payment method and collector',
            $paidPost['status'] === 302 && $paidIssuance !== null && $ledger !== null
            && (float) $ledger['fee_amount'] === 25.0
            && $ledger['payment_method'] === 'bank_transfer' && $ledger['reconciliation_status'] === 'pending'
            && (int) $ledger['collector_id'] === $staffId
            && (int) db_val('SELECT COUNT(*) FROM cash_collection_ledger WHERE issuance_id = ?', [$paidIssuanceId]) === 1);

         $adminLedger = $adm->get('/admin/ledger.php');
        $captainLedger = $cap->get('/admin/ledger.php');
        record('B8-7', 'Captain has read-only cash ledger access; secretary and clerk are denied',
            $adminLedger['status'] === 200 && $captainLedger['status'] === 200
            && $sec->get('/admin/ledger.php')['status'] === 403
            && $clk->get('/admin/ledger.php')['status'] === 403
            && str_contains($adminLedger['body'], 'Cash Collection Ledger')
            && !str_contains($captainLedger['body'], 'Record a missing transaction')
            && !str_contains($captainLedger['body'], 'Save edit')
            && !str_contains($captainLedger['body'], '<th>Actions</th>'));

        if ($ledger !== null && $paidIssuanceId !== null) {
            $ledgerId = (int) $ledger['ledger_id'];
            $beforeCaptainAttempt = db_one('SELECT fee_amount, payment_method, notes FROM cash_collection_ledger WHERE ledger_id = ?', [$ledgerId]);
            $captainAttempt = $cap->post('/admin/ledger.php', [
                '_csrf' => $cap->token('/admin/ledger.php'), 'do' => 'update', 'id' => (string) $ledgerId,
                'transaction_date' => date('Y-m-d\\TH:i'), 'fee_amount' => '999.00',
                'payment_method' => 'other', 'notes' => 'Captain must not edit',
            ]);
            $afterCaptainAttempt = db_one('SELECT fee_amount, payment_method, notes FROM cash_collection_ledger WHERE ledger_id = ?', [$ledgerId]);
            record('B8-7a', 'Captain direct POST cannot edit the ledger; values remain unchanged',
                $captainAttempt['status'] === 403
                && $beforeCaptainAttempt === $afterCaptainAttempt);

            $edit = $adm->post('/admin/ledger.php', [
                '_csrf' => $adm->token('/admin/ledger.php'), 'do' => 'update', 'id' => (string) $ledgerId,
                'transaction_date' => date('Y-m-d\\TH:i'), 'fee_amount' => '27.50',
                'payment_method' => 'other', 'notes' => 'ZZ-B8 reviewed edit',
            ]);
            $updated = db_one('SELECT * FROM cash_collection_ledger WHERE ledger_id = ?', [$ledgerId]);
            record('B8-8', 'Ledger update persists amount, method, date and notes',
                $edit['status'] === 302 && (float) ($updated['fee_amount'] ?? 0) === 27.5
                && (string) ($updated['payment_method'] ?? '') === 'other'
                && (string) ($updated['notes'] ?? '') === 'ZZ-B8 reviewed edit');

            $reconcile = $adm->post('/admin/ledger.php', [
                '_csrf' => $adm->token('/admin/ledger.php'), 'do' => 'reconcile', 'id' => (string) $ledgerId, 'to' => 'reconciled',
            ]);
            $updated = db_one('SELECT * FROM cash_collection_ledger WHERE ledger_id = ?', [$ledgerId]);
            $ref = (string) $paidIssuance['reference_no'];
            $historyReconciled = $sec->get('/certificates/history.php?q=' . urlencode($ref) . '&reconciliation=reconciled');
            $historyPending = $sec->get('/certificates/history.php?q=' . urlencode($ref) . '&reconciliation=unreconciled');
            record('B8-9', 'History filters reflect reconciliation and totals come from ledger amount rather than issuance snapshot',
                $reconcile['status'] === 302 && ($updated['reconciliation_status'] ?? '') === 'reconciled'
                && $updated['reconciled_at'] !== null && str_contains($historyReconciled['body'], '27.50')
                && str_contains($historyReconciled['body'], 'Reconciled')
                && str_contains($historyPending['body'], 'No certificates issued yet.'));

            $lockedEdit = $adm->post('/admin/ledger.php', [
                '_csrf' => $adm->token('/admin/ledger.php'), 'do' => 'update', 'id' => (string) $ledgerId,
                'transaction_date' => date('Y-m-d\\TH:i'), 'fee_amount' => '35.00',
                'payment_method' => 'cash', 'notes' => 'ZZ-B8 invalid reconciled edit',
            ]);
            $lockedRow = db_one('SELECT * FROM cash_collection_ledger WHERE ledger_id = ?', [$ledgerId]);
            record('B8-10', 'Reconciled ledger rows cannot be edited without first returning to Pending',
                $lockedEdit['status'] === 200 && str_contains($lockedEdit['body'], 'Mark this transaction Pending before editing')
                && (float) ($lockedRow['fee_amount'] ?? 0) === 27.5 && ($lockedRow['reconciliation_status'] ?? '') === 'reconciled');

            $csv = $sec->get('/certificates/history_export.php?q=' . urlencode($ref) . '&reconciliation=reconciled');
            record('B8-11', 'History CSV contains cash-ledger amount and reconciliation status',
                $csv['status'] === 200 && str_contains($csv['body'], 'Cash ledger amount')
                && str_contains($csv['body'], '27.50') && str_contains(strtolower($csv['body']), 'reconciled'));

            $pending = $adm->post('/admin/ledger.php', [
                '_csrf' => $adm->token('/admin/ledger.php'), 'do' => 'reconcile', 'id' => (string) $ledgerId, 'to' => 'pending',
            ]);
            $delete = $adm->post('/admin/ledger.php', [
                '_csrf' => $adm->token('/admin/ledger.php'), 'do' => 'delete', 'id' => (string) $ledgerId,
            ]);
            record('B8-12', 'Pending ledger records can be deleted with an audit record',
                $pending['status'] === 302 && $delete['status'] === 302
                && db_one('SELECT ledger_id FROM cash_collection_ledger WHERE ledger_id = ?', [$ledgerId]) === null
                && (int) db_val("SELECT COUNT(*) FROM audit_log WHERE action = 'cash_ledger_deleted' AND entity_id = ?", [$ledgerId]) > 0);

            $legacyDate = date('Y-m-d\\TH:i');
            $restore = $adm->post('/admin/ledger.php', [
                '_csrf' => $adm->token('/admin/ledger.php'), 'do' => 'create',
                'issuance_id' => (string) $paidIssuanceId, 'payment_method' => 'cash',
                'transaction_date' => $legacyDate, 'collector_name' => 'ZZ B8 Historical Collector',
            ]);
            $restored = db_one('SELECT * FROM cash_collection_ledger WHERE issuance_id = ?', [$paidIssuanceId]);
            record('B8-13', 'Administrator backfill stores the actual legacy transaction date and collector name',
                $restore['status'] === 302 && $restored !== null
                && $restored['reconciliation_status'] === 'pending' && $restored['payment_method'] === 'cash'
                && ($restored['collector_name'] ?? '') === 'ZZ B8 Historical Collector'
                && str_starts_with((string) $restored['transaction_date'], str_replace('T', ' ', $legacyDate)));
        } else {
            for ($n = 8; $n <= 13; $n++) { record('B8-' . $n, 'Cash ledger lifecycle prerequisite', null, 'Paid issuance/ledger setup failed'); }
        }

        $schemaOutput = []; $schemaCode = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/schema_check.php') . ' 2>&1', $schemaOutput, $schemaCode);
        record('B8-14', 'Expected schema agrees with the migrated database', $schemaCode === 0, $schemaCode === 0 ? '' : implode(' | ', array_slice($schemaOutput, 0, 4)));
    } finally {
        $cleanup();
        if (is_array($signatureFixture)) { fx_restore_chairman_signature($signatureFixture); }
        @unlink($tmp);
    }
}
