<?php

declare(strict_types=1);

namespace Tarjim\Dump;

final class DumpResult
{
    public const OK = 'ok';
    public const FAILED = 'failed';
    public const MISCONFIGURED = 'misconfigured';
    public const NO_COPY = 'noCopy';

    /** @var string one of the constants above */
    public $status;

    /** @var list<string> files written, relative to the output folder (`spa/en.json`) */
    public $written = [];

    /** @var list<string> files whose bytes were already right, left untouched */
    public $unchanged = [];

    /** @var list<string> files of a language no longer in the release, left as they were */
    public $kept = [];

    /** @var string */
    public $message = '';

    public function __construct(string $status, string $message = '')
    {
        $this->status = $status;
        $this->message = $message;
    }
}
