<?php

namespace App\Support;

use RuntimeException;

/** A backup that didn't work. The message is in plain words: administrators see it on the Account page. */
final class BackupFailed extends RuntimeException {}
