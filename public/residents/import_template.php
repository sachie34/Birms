<?php
/** Retired legacy route: the revised MSIT SRS replaces this workflow. */
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';

require_login();
require_permission('residents.add');
flash_add(
    'warning',
    'The household-based CSV template is retired. '
        . 'Resident registration and updates are handled through the revised individual resident profile; '
        . 'CSV import is not currently part of this workflow.'
);
redirect('residents/index.php');
