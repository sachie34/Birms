<?php
/** POST-only resident archive/restore actions. Resident status is edited through the SRS profile form. */
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';

require_login();
$action = post_str('action');
$id = post_int('id');
if (!in_array($action, ['archive','restore'], true) || $id === null) { abort(404, 'Unknown resident action.'); }
require_csrf();
if ($action === 'archive') { require_permission('residents.archive'); }
else { require_permission('residents.restore'); }

try {
    db_transaction(function () use ($action, $id): void {
        $resident = db_one(
            'SELECT resident_id, resident_no, last_name, first_name, archived_at
             FROM residents WHERE resident_id = ? FOR UPDATE',
            [$id]
        );
        if ($resident === null) {
            throw new RuntimeException('not-found');
        }

        $name = trim(
            (string) ($resident['resident_no'] ?? '')
            . ' ' . $resident['last_name'] . ', ' . $resident['first_name']
        );

        if ($action === 'archive') {
            if ($resident['archived_at'] !== null) {
                throw new RuntimeException('already-archived');
            }
            $changed = db_exec(
                'UPDATE residents SET archived_at = NOW() WHERE resident_id = ? AND archived_at IS NULL',
                [$id]
            );
            if ($changed !== 1) {
                throw new RuntimeException('state-changed');
            }
            audit('resident_archived', 'Residents', 'Success', 'Archived: ' . $name, 'resident', $id);
            return;
        }

        if ($resident['archived_at'] === null) {
            throw new RuntimeException('not-archived');
        }
        $changed = db_exec(
            'UPDATE residents SET archived_at = NULL WHERE resident_id = ? AND archived_at IS NOT NULL',
            [$id]
        );
        if ($changed !== 1) {
            throw new RuntimeException('state-changed');
        }
        audit('resident_restored', 'Residents', 'Success', 'Restored: ' . $name, 'resident', $id);
    });
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'not-found') {
        abort(404, 'That resident was not found.');
    }
    flash_add('warning', match ($e->getMessage()) {
        'already-archived' => 'This resident is already archived.',
        'not-archived' => 'This resident is not archived.',
        default => 'The resident action could not be completed because the record changed. Refresh and try again.',
    });
    redirect('residents/view.php', ['id' => $id]);
} catch (PDOException $e) {
    error_log('BIRMS resident archive database error: ' . $e->getMessage());
    flash_add('danger', 'The resident record could not be updated because of a database error.');
    redirect('residents/view.php', ['id' => $id]);
}
flash_add('success', $action === 'archive' ? 'Resident archived. The record was retained.' : 'Resident restored.');
redirect('residents/view.php', ['id' => $id]);
