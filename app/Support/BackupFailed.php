<?php

namespace App\Support;

use RuntimeException;

/** A backup that didn't work. The message is in plain words: administrators see it in Settings, under Backups. */
final class BackupFailed extends RuntimeException {}
