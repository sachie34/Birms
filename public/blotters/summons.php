<?php
/** Printable summons for a scheduled hearing. The official wording comes from Settings; nothing is guessed. */
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';

require_login();
require_permission('hearings.view');
$hid = get_int('id');
$h = $hid === null ? null : db_one('SELECT h.hearing_id, h.scheduled_at, h.venue, h.status, h.summons_count, b.blotter_id, b.case_no, b.msit_status AS case_status, b.archived_at
    FROM hearings h JOIN blotters b ON b.blotter_id = h.blotter_id WHERE h.hearing_id = ?', [$hid]);
if ($h === null) { abort(404, 'That hearing was not found.'); }
$case = ['case_no' => $h['case_no']];
$parties = case_parties((int) $h['blotter_id']);
$body = (string) setting('summons_wording', '');
$vars = summons_vars($case, $h, $parties);
$blockers = summons_blockers($body, $vars, $parties, $h);

if ($blockers && !is_post()) {
    render_header('Summons', [['Hearings', 'blotters/hearings.php'], ['Summons', null]], 'hearings');
    page_head('Summons cannot be printed yet', (string) $h['case_no']);
    echo '<div class="alert alert-warning"><ul class="mb-0">'; foreach ($blockers as $bl) { echo '<li>' . e($bl) . '</li>'; } echo '</ul></div>';
    echo btn_link('blotters/view.php?id=' . (int) $h['blotter_id'], 'Back to the case', 'btn-light border', 'bi-arrow-left');
    render_footer(); exit;
}
if (is_post()) {
    require_csrf();
    if (post_str('do') !== 'record_print') { abort(400, 'Unknown print action.'); }
    require_permission('hearings.add');
    if ($blockers) { abort(422, 'This summons cannot be printed yet.'); }
    $previewScheduledAt = post_str('preview_scheduled_at');
    $previewVenue = post_str('preview_venue');
    try {
        // Match hearing-action lock order: case first, then hearing. A finalized case cannot
        // receive a new summons-print event from a page that was opened earlier.
        $summonsCount = db_transaction(function () use ($h, $previewScheduledAt, $previewVenue): int {
            $caseRow = db_one(
                'SELECT blotter_id, case_no, msit_status, archived_at FROM blotters WHERE blotter_id = ? FOR UPDATE',
                [(int) $h['blotter_id']]
            );
            $hearingRow = db_one(
                'SELECT hearing_id, blotter_id, scheduled_at, venue, status FROM hearings WHERE hearing_id = ? FOR UPDATE',
                [(int) $h['hearing_id']]
            );
            if ($caseRow === null || $hearingRow === null
                || (int) $hearingRow['blotter_id'] !== (int) $h['blotter_id']) {
                throw new DomainException('The case or hearing is no longer available. Reload the page.');
            }
            if (!case_is_open($caseRow)) {
                throw new DomainException('A summons cannot be printed after the case has been resolved, dismissed or archived.');
            }
            if ($hearingRow['status'] !== 'Scheduled') {
                throw new DomainException('A summons can only be printed for a hearing that is still Scheduled.');
            }
            if ((string) $hearingRow['scheduled_at'] !== $previewScheduledAt
                || (string) $hearingRow['venue'] !== $previewVenue
                || (string) $hearingRow['scheduled_at'] !== (string) $h['scheduled_at']
                || (string) $hearingRow['venue'] !== (string) $h['venue']) {
                throw new DomainException('The hearing date, time or venue changed after this summons preview was opened. Reload the page before printing.');
            }

            $updated = db_exec(
                "UPDATE hearings SET summons_count = summons_count + 1
                 WHERE hearing_id = ? AND status = 'Scheduled'",
                [(int) $hearingRow['hearing_id']]
            );
            if ($updated !== 1) {
                throw new DomainException('The hearing changed before the print event could be recorded. Reload the page.');
            }
            $count = (int) db_val('SELECT summons_count FROM hearings WHERE hearing_id = ?', [(int) $hearingRow['hearing_id']]);
            audit(
                'summons_printed',
                'Blotter',
                'Success',
                $caseRow['case_no'] . ': summons printed for hearing of '
                    . date('j M Y g:i A', strtotime((string) $hearingRow['scheduled_at'])),
                'blotter',
                (int) $caseRow['blotter_id']
            );
            return $count;
        });
    } catch (DomainException $printError) {
        http_response_code(409);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'error' => $printError->getMessage()], JSON_THROW_ON_ERROR);
        exit;
    }

    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => true, 'counted' => true, 'summons_count' => $summonsCount], JSON_THROW_ON_ERROR);
    exit;
}
$asset = fn(string $p): string => e(base_url('assets/' . $p));
$text = render_template($body, $vars);
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Summons <?= e((string) $h['case_no']) ?> | <?= e((string) config('app_name')) ?></title>
<link rel="stylesheet" href="<?= $asset('vendor/bootstrap/css/bootstrap.min.css') ?>"><link rel="stylesheet" href="<?= $asset('vendor/bootstrap-icons/bootstrap-icons.min.css') ?>"><link rel="stylesheet" href="<?= $asset('css/birms.css') ?>"></head>
<body>
  <div class="cert-wrap">
    <div class="cert-bar no-print"><a class="btn btn-light border" href="<?= e(base_url('blotters/view.php?id=' . (int) $h['blotter_id'])) ?>"><i class="bi bi-arrow-left me-1"></i>Back to the case</a>
      <?php if (can('hearings.add')): ?>
        <form
          id="summons-print-form"
          class="d-none"
          method="post"
          action="<?= e(base_url('blotters/summons.php?id=' . (int) $h['hearing_id'])) ?>"
        >
          <?= csrf_field() ?>
          <input type="hidden" name="do" value="record_print">
          <input type="hidden" name="preview_scheduled_at" value="<?= e((string) $h['scheduled_at']) ?>">
          <input type="hidden" name="preview_venue" value="<?= e((string) $h['venue']) ?>">
        </form>
        <button class="btn btn-primary" type="button" data-print data-print-record-form="summons-print-form"><i class="bi bi-printer me-1"></i>Print</button>
      <?php else: ?>
        <span class="text-muted small">Read-only preview. Only Secretary/Admin can print.</span>
      <?php endif; ?>
      <span class="text-muted small">Provisional layout until the Barangay Secretary approves the official format.</span></div>
    <div class="cert-sheet">
      <div class="cert-head"><div class="l1">Republic of the Philippines</div><div class="l1">Province of <?= e($vars['province']) ?> · Municipality of <?= e($vars['municipality']) ?></div><div class="l3"><?= e(barangay_title()) ?></div></div>
      <div class="cert-title">SUMMONS</div>
      <div class="cert-body"><?= e($text) ?></div>
      <div class="cert-sign"><span class="name"><?= e($vars['captain_name']) ?>&nbsp;</span><span class="role"><?= $vars['captain_name'] !== '' ? 'Barangay Captain' : 'Authorized signatory' ?></span></div>
      <div class="cert-foot"><span>Case <?= e((string) $h['case_no']) ?> · Hearing <?= e(fmt_dt((string) $h['scheduled_at'])) ?></span><span>Printed <?= e(date('j F Y')) ?></span></div>
    </div>
  </div>
<script src="<?= $asset('vendor/bootstrap/js/bootstrap.bundle.min.js') ?>"></script><script src="<?= $asset('js/app.js') ?>"></script>
</body></html>
