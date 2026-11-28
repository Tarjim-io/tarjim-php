<?php

declare(strict_types=1);

namespace Tarjim\Tests\Dump;

use Tarjim\Dump\DumpResult;
use Tarjim\Tests\Lookup\LookupCase;
use Tarjim\Tests\Support\FaultyDisk;
use Tarjim\Tests\Support\ReleaseBuilder;

/** Browser files written from the held release: `<out>/<bundle>/<locale>.json`. */
final class DumpTest extends LookupCase
{
    /** @var string */
    private $out;

    protected function setUp(): void
    {
        parent::setUp();
        $this->out = $this->root . '/public/i18n';
    }

    private const FLAT = ['type' => 'custom', 'name' => 'spa', 'layout' => 'flat'];

    private function spa(string $id = '7', string $hello = 'Hello'): ReleaseBuilder
    {
        $release = self::leaves(new ReleaseBuilder($id), 'cb1', self::FLAT, 'en', [
            'Page.Title' => ['id' => '1', 'value' => $hello],
            'logo' => ['id' => '2', 'type' => 'image', 'value' => 'https://cdn.example.test/a/logo.png', 'attributes' => ['alt' => 'Logo']],
            'empty' => ['id' => '3', 'value' => ''],
            'nothing' => ['id' => '4', 'value' => null],
            'no.value' => ['id' => '5'],
            'arabic' => ['id' => '6', 'value' => 'مرحبا / أهلا'],
            '404' => ['id' => '7', 'value' => 'Not found'],
        ]);
        self::leaves($release, 'cb1', self::FLAT, 'fr', ['Page.Title' => ['id' => '1', 'value' => 'Bonjour']]);
        self::leaves($release, 'ns2', ['type' => 'namespace', 'name' => 'emails', 'layout' => 'flat'], 'en', ['subject' => ['id' => '9', 'value' => 'Hi']]);
        self::leaves($release, 'cb3', ['type' => 'custom', 'name' => 'app', 'layout' => 'nested'], 'en', []);

        return $release;
    }

    private function dump(array $bundles, array $overrides = []): DumpResult
    {
        return $this->client($overrides)->dump($this->out, $bundles);
    }

    public function testWritesOneFlatFilePerLanguageWithValuesAsStored(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $result = $this->dump(['spa']);

        self::assertSame(DumpResult::OK, $result->status, $result->message);
        $written = $result->written;
        sort($written);
        self::assertSame(['spa/en.json', 'spa/fr.json'], $written);
        self::assertSame(
            '{"Page.Title":"Hello","logo":"https://cdn.example.test/a/logo.png","empty":"","nothing":null,"arabic":"مرحبا / أهلا","404":"Not found"}',
            file_get_contents($this->out . '/spa/en.json')
        );
        self::assertSame('{"Page.Title":"Bonjour"}', file_get_contents($this->out . '/spa/fr.json'));
    }

    public function testWritesOnlyTheNamedBundles(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $this->dump(['emails']);

        self::assertFileExists($this->out . '/emails/en.json');
        self::assertDirectoryDoesNotExist($this->out . '/spa');
    }

    public function testSeveralBundlesAtOnce(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $this->dump(['spa', 'emails']);

        self::assertFileExists($this->out . '/spa/en.json');
        self::assertFileExists($this->out . '/emails/en.json');
    }

    public function testNeverCallsTarjim(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $this->dump(['spa'], ['key' => null, 'deliveryUrl' => null]);

        self::assertSame([], $this->fake->requests);
        self::assertFileExists($this->out . '/spa/en.json');
    }

    public function testAFileThatWouldNotChangeIsNotRewritten(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $this->dump(['spa']);
        touch($this->out . '/spa/en.json', 1000000000);
        clearstatcache();
        $result = $this->dump(['spa']);

        self::assertSame(DumpResult::OK, $result->status);
        self::assertSame([], $result->written);
        $unchanged = $result->unchanged;
        sort($unchanged);
        self::assertSame(['spa/en.json', 'spa/fr.json'], $unchanged);
        clearstatcache();
        self::assertSame(1000000000, filemtime($this->out . '/spa/en.json'));
    }

    public function testANewReleaseRewritesOnlyWhatChanged(): void
    {
        $this->installed($this->spa('7', 'Hello'), ['bundle' => 'spa']);
        $this->dump(['spa']);
        $this->laterBy(61);
        $this->installed($this->spa('8', 'Hi there'), ['bundle' => 'spa']);
        $result = $this->dump(['spa']);

        self::assertSame(['spa/en.json'], $result->written);
        self::assertSame(['spa/fr.json'], $result->unchanged);
        self::assertStringContainsString('"Hi there"', (string) file_get_contents($this->out . '/spa/en.json'));
    }

    public function testNoTemporaryFileIsLeft(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $this->dump(['spa']);

        self::assertSame(['en.json', 'fr.json'], array_values(array_diff(scandir($this->out . '/spa') ?: [], ['.', '..'])));
    }

    public function testAWriteThatFailsLeavesTheOldFile(): void
    {
        $this->installed($this->spa('7', 'Hello'), ['bundle' => 'spa']);
        $this->dump(['spa']);
        $this->laterBy(61);
        $this->installed($this->spa('8', 'Changed'), ['bundle' => 'spa']);
        $disk = new FaultyDisk();
        $disk->failPutsMatching = '#/spa/en\.json$#';
        $result = $this->dump(['spa'], ['disk' => $disk]);

        self::assertSame(DumpResult::FAILED, $result->status);
        self::assertStringContainsString('"Hello"', (string) file_get_contents($this->out . '/spa/en.json'));
    }

    public function testALanguageNoLongerReleasedKeepsItsFile(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $this->dump(['spa']);
        $this->laterBy(61);
        $only = self::leaves(new ReleaseBuilder('8'), 'cb1', self::FLAT, 'en', ['Page.Title' => ['id' => '1', 'value' => 'Hello']]);
        $this->installed($only, ['bundle' => 'spa']);
        $result = $this->dump(['spa']);

        self::assertSame(DumpResult::OK, $result->status);
        self::assertSame(['spa/fr.json'], $result->kept);
        self::assertStringContainsString('fr.json', $result->message);
        self::assertSame('{"Page.Title":"Bonjour"}', file_get_contents($this->out . '/spa/fr.json'));
    }

    public function testNoBundleNamedIsMisconfiguredAndListsTheHeldOnes(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $result = $this->dump([]);

        self::assertSame(DumpResult::MISCONFIGURED, $result->status);
        self::assertStringContainsString('app, emails, spa', $result->message);
        self::assertDirectoryDoesNotExist($this->out);
    }

    public function testABundleNotHeldWritesNothingAtAll(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $result = $this->dump(['spa', 'missing']);

        self::assertSame(DumpResult::MISCONFIGURED, $result->status);
        self::assertStringContainsString("'missing'", $result->message);
        self::assertStringContainsString('app, emails, spa', $result->message);
        self::assertDirectoryDoesNotExist($this->out);
    }

    public function testANestedBundleIsNotSupportedYet(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $result = $this->dump(['app']);

        self::assertSame(DumpResult::MISCONFIGURED, $result->status);
        self::assertStringContainsString('not supported yet', $result->message);
        self::assertDirectoryDoesNotExist($this->out);
    }

    public function testNothingHeldWritesNothing(): void
    {
        mkdir($this->out . '/spa', 0755, true);
        file_put_contents($this->out . '/spa/en.json', '{"old":"file"}');
        $result = $this->dump(['spa']);

        self::assertSame(DumpResult::NO_COPY, $result->status);
        self::assertSame('{"old":"file"}', file_get_contents($this->out . '/spa/en.json'));
    }

    public function testARelativeOutputFolderIsMisconfigured(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $result = $this->client()->dump('public/i18n', ['spa']);

        self::assertSame(DumpResult::MISCONFIGURED, $result->status);
    }

    /** @return iterable<string, array{string}> */
    public function unsafeBundleNames(): iterable
    {
        yield 'parent' => ['..'];
        yield 'a path' => ['../escape'];
        yield 'a slash' => ['a/b'];
        yield 'hidden' => ['.hidden'];
        yield 'a backslash' => ['a\\b'];
    }

    /** @dataProvider unsafeBundleNames */
    public function testABundleNameThatCannotBeAFolderIsRefused(string $name): void
    {
        $release = self::leaves(new ReleaseBuilder('7'), 'cb1', ['type' => 'custom', 'name' => $name, 'layout' => 'flat'], 'en', ['k' => ['id' => '1', 'value' => 'v']]);
        $this->installed($release, ['bundle' => $name]);
        $result = $this->dump([$name]);

        self::assertSame(DumpResult::MISCONFIGURED, $result->status);
        self::assertSame([], array_values(array_diff(scandir($this->root) ?: [], ['.', '..', 'store'])));
    }

    public function testALanguageThatCannotBeAFileNameIsRefused(): void
    {
        $release = self::leaves(new ReleaseBuilder('7'), 'cb1', self::FLAT, 'en', ['k' => ['id' => '1', 'value' => 'v']]);
        self::leaves($release, 'cb1', self::FLAT, '../../escape', ['k' => ['id' => '1', 'value' => 'v']]);
        $this->installed($release, ['bundle' => 'spa']);
        $result = $this->dump(['spa']);

        self::assertSame(DumpResult::MISCONFIGURED, $result->status);
        self::assertSame([], array_values(array_diff(scandir($this->root) ?: [], ['.', '..', 'store'])));
    }

    public function testFilesGetPlainModes(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        $previous = umask(0077);
        try {
            $this->dump(['spa']);
        } finally {
            umask($previous);
        }
        clearstatcache();

        self::assertSame('0644', substr(sprintf('%o', fileperms($this->out . '/spa/en.json')), -4));
        self::assertSame('0755', substr(sprintf('%o', fileperms($this->out . '/spa')), -4));
    }

    public function testALinkInTheOutputFolderIsNotFollowed(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        mkdir($this->out, 0755, true);
        mkdir($this->root . '/elsewhere', 0755, true);
        symlink($this->root . '/elsewhere', $this->out . '/spa');
        $result = $this->dump(['spa']);

        self::assertSame(DumpResult::FAILED, $result->status);
        self::assertSame([], array_values(array_diff(scandir($this->root . '/elsewhere') ?: [], ['.', '..'])));
    }

    public function testALinkedFileIsNotWrittenThrough(): void
    {
        $this->installed($this->spa(), ['bundle' => 'spa']);
        mkdir($this->out . '/spa', 0755, true);
        file_put_contents($this->root . '/target.txt', 'keep');
        symlink($this->root . '/target.txt', $this->out . '/spa/en.json');
        $result = $this->dump(['spa']);

        self::assertSame(DumpResult::FAILED, $result->status);
        self::assertSame('keep', file_get_contents($this->root . '/target.txt'));
    }
}

