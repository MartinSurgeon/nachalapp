<?php

namespace App\Support\Sms;

use RuntimeException;

/** Sending failed. The message is written for the person who pressed Send. */
class SmsException extends RuntimeException {}
