<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Catalog\Listeners\LibraryFilesChanged;
use Modules\Library\Events\LibraryChanges;

Events::on(LibraryChanges::EVENT, LibraryFilesChanged::handle(...));
