<?php
/** Retired legacy route: the household-based resident importer is no longer part of the revised MSIT SRS. */
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';

require_login();
require_permission('residents.add');
abort(404, 'The legacy household-based resident import workflow has been retired.');
