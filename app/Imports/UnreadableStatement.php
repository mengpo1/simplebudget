<?php

namespace App\Imports;

use RuntimeException;

/**
 * The whole file cannot be read as a bank statement. The message is in French and can be shown as
 * it is; it never quotes the content of a line (no banking data in technical messages).
 */
final class UnreadableStatement extends RuntimeException {}
