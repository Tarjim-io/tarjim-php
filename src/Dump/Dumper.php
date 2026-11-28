<?php

declare(strict_types=1);

namespace Tarjim\Dump;

use Tarjim\Lookup\BundleChoice;
use Tarjim\Store\Disk;
use Tarjim\Store\Store;

/** Writes the held release's named flat bundles as `<out>/<bundle>/<locale>.json` for browser code. */
final class Dumper
{
    // A bundle or language name becomes a path segment; anything else is refused, never cleaned up.
    private const SEGMENT = '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/D';

    /** @var Store */
    private $store;

    /** @var Disk */
    private $disk;

    public function __construct(Store $store, Disk $disk)
    {
        $this->store = $store;
        $this->disk = $disk;
    }

    /** @param list<string> $names */
    public function run(string $out, array $names): DumpResult
    {
        if ($out === '' || preg_match('#^(/|[A-Za-z]:[\\\\/])#', $out) !== 1) {
            return new DumpResult(DumpResult::MISCONFIGURED, 'the output folder must be an absolute path');
        }
        $out = rtrim($out, '/\\');
        $index = $this->store->held() === null ? null : $this->store->currentIndex();
        if ($index === null) {
            return new DumpResult(DumpResult::NO_COPY, 'no usable copy is held: run `tarjim-php refresh` first');
        }
        $bundles = $index['bundles'];
        $held = self::names($bundles);
        if ($names === []) {
            return new DumpResult(DumpResult::MISCONFIGURED, 'name the bundles to write with --bundle; the release has: ' . $held);
        }

        // Every bundle and file is checked before the first write, so a bad request writes nothing.
        $plan = [];
        foreach (array_values(array_unique($names)) as $name) {
            $id = BundleChoice::find($bundles, $name);
            if ($id === null) {
                return new DumpResult(DumpResult::MISCONFIGURED, "the bundle '" . $name . "' is not in release " . $index['name'] . '; it has: ' . $held);
            }
            if (!BundleChoice::isFlat($bundles[$id]['layout'])) {
                return new DumpResult(DumpResult::MISCONFIGURED, "the bundle '" . $name . "' is not flat; writing nested bundles is not supported yet");
            }
            if (preg_match(self::SEGMENT, $name) !== 1) {
                return new DumpResult(DumpResult::MISCONFIGURED, "the bundle name '" . $name . "' cannot be used as a folder name");
            }
            $files = [];
            foreach ($bundles[$id]['languages'] as $language => $hash) {
                $language = (string) $language;
                if (preg_match(self::SEGMENT, $language) !== 1) {
                    return new DumpResult(DumpResult::MISCONFIGURED, "the language '" . $language . "' of bundle '" . $name . "' cannot be used as a file name");
                }
                $bytes = self::fileOf($this->store->readObject($hash));
                if ($bytes === null) {
                    return new DumpResult(DumpResult::FAILED, "the held text of bundle '" . $name . "' in " . $language . ' could not be read');
                }
                $files[$language . '.json'] = $bytes;
            }
            $plan[$name] = $files;
        }

        $result = new DumpResult(DumpResult::OK);
        // A link would send the write, or the unchanged check, to wherever it points.
        if (is_link($out)) {
            return self::failed($result, 'the output folder is a link; give its real path');
        }
        foreach ($plan as $name => $files) {
            $folder = $out . '/' . $name;
            if (is_link($folder)) {
                return self::failed($result, $name . ' is a link inside the output folder');
            }
            if (!$this->disk->ensureDir($folder)) {
                return self::failed($result, 'the folder ' . $folder . ' could not be created');
            }
            foreach ($files as $file => $bytes) {
                $path = $folder . '/' . $file;
                if (is_link($path)) {
                    return self::failed($result, $name . '/' . $file . ' is a link');
                }
                if ($this->disk->read($path) === $bytes) {
                    $result->unchanged[] = $name . '/' . $file;
                    continue;
                }
                if (!$this->disk->put($path, $bytes)) {
                    return self::failed($result, $name . '/' . $file . ' could not be written');
                }
                $result->written[] = $name . '/' . $file;
            }
            foreach ($this->disk->files($folder) as $existing) {
                if (substr($existing, -5) === '.json' && $existing[0] !== '.' && !isset($files[$existing])) {
                    $result->kept[] = $name . '/' . $existing;
                }
            }
        }
        sort($result->kept);
        $result->message = count($result->written) . ' written, ' . count($result->unchanged) . ' unchanged';
        if ($result->kept !== []) {
            // Deleting a file in a public folder is the riskier default; the app decides.
            $result->message .= '; no longer in release ' . $index['name'] . ', left as they were: ' . implode(', ', $result->kept);
        }

        return $result;
    }

    /**
     * The flat `{key: value}` file of one language, values exactly as the release stores them (an
     * image's URL, an empty string, null), as the API writes a flat bundle's JSON. A leaf with no
     * value is left out, as it is there.
     */
    private static function fileOf(?string $object): ?string
    {
        $slice = $object === null ? null : json_decode($object, true);
        if (!is_array($slice) || !is_array($slice['keys'] ?? null)) {
            return null;
        }
        // Built pair by pair: a PHP array of keys like "0", "1" would encode as a list, and an object
        // cannot hold an empty key name.
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        $pairs = [];
        foreach ($slice['keys'] as $key => $leaf) {
            if (!is_array($leaf) || !array_key_exists('value', $leaf)) {
                continue;
            }
            $name = json_encode((string) $key, $flags);
            $value = json_encode($leaf['value'], $flags);
            if (!is_string($name) || !is_string($value)) {
                return null;
            }
            $pairs[] = $name . ':' . $value;
        }

        return '{' . implode(',', $pairs) . '}';
    }

    /** @param array<string, array{type: string, name: string, layout: string|null, languages: array<string, string>}> $bundles */
    private static function names(array $bundles): string
    {
        $names = array_values(array_unique(array_map(static function (array $bundle): string {
            return $bundle['name'];
        }, $bundles)));
        sort($names, SORT_STRING);

        return $names === [] ? 'no bundles' : implode(', ', $names);
    }

    private static function failed(DumpResult $result, string $message): DumpResult
    {
        $result->status = DumpResult::FAILED;
        $result->message = $message . ' (written so far: ' . (count($result->written) === 0 ? 'none' : implode(', ', $result->written)) . ')';

        return $result;
    }
}
