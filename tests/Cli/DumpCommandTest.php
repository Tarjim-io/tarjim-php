<?php

declare(strict_types=1);

namespace Tarjim\Tests\Cli;

use Tarjim\Tests\Support\ReleaseBuilder;

/** `dump`: 0 ok (also when nothing changed), 1 a write failed, 2 usage or a bundle problem, 4 nothing held. */
final class DumpCommandTest extends CliCase
{
    private function hold(): void
    {
        $release = (new ReleaseBuilder('7'))
            ->flat('cb1', 'custom', 'spa', 'en', ['hello' => 'Hello'])
            ->flat('ns2', 'namespace', 'emails', 'en', ['subject' => 'Hi']);
        $this->serve($release);
        self::assertSame(0, $this->cli(['refresh', '--config={config}'], ['bundle' => 'spa']));
    }

    public function testWritesTheNamedBundlesAndExitsZero(): void
    {
        $this->hold();
        $code = $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public', '--bundle=spa', '--bundle=emails']);

        self::assertSame(0, $code, $this->err);
        self::assertSame('{"hello":"Hello"}', file_get_contents($this->root . '/public/spa/en.json'));
        self::assertFileExists($this->root . '/public/emails/en.json');
        self::assertStringContainsString('spa/en.json', $this->out);
    }

    public function testNothingChangedIsStillZero(): void
    {
        $this->hold();
        $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public', '--bundle=spa']);

        self::assertSame(0, $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public', '--bundle=spa']));
    }

    public function testNoBundleIsTwoAndListsTheHeldBundles(): void
    {
        $this->hold();

        self::assertSame(2, $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public']));
        self::assertStringContainsString('emails, spa', $this->err);
    }

    public function testAnUnknownBundleIsTwo(): void
    {
        $this->hold();

        self::assertSame(2, $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public', '--bundle=nope']));
        self::assertDirectoryDoesNotExist($this->root . '/public');
    }

    public function testNothingHeldIsFour(): void
    {
        self::assertSame(4, $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public', '--bundle=spa']));
        self::assertSame([], $this->fake->requests);
    }

    public function testAFailedWriteIsOne(): void
    {
        $this->hold();
        $disk = new \Tarjim\Tests\Support\FaultyDisk();
        $disk->failPutsMatching = '#/public/#';

        self::assertSame(1, $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public', '--bundle=spa'], ['disk' => $disk]));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public function badArguments(): iterable
    {
        yield 'no out' => [['dump', '--config={config}', '--bundle=spa'], '--out'];
        yield 'a relative out' => [['dump', '--config={config}', '--out=public', '--bundle=spa'], '--out'];
        yield 'no config' => [['dump', '--out=/tmp/x', '--bundle=spa'], '--config'];
        yield 'an empty bundle' => [['dump', '--config={config}', '--out=/tmp/x', '--bundle='], '--bundle'];
        yield 'an unknown option' => [['dump', '--config={config}', '--out=/tmp/x', '--bundle=spa', '--force'], '--force'];
    }

    /**
     * @dataProvider badArguments
     * @param list<string> $args
     */
    public function testBadArgumentsAreTwo(array $args, string $named): void
    {
        self::assertSame(2, $this->cli($args));
        self::assertMatchesRegularExpression('/^tarjim-php: .*' . preg_quote($named, '/') . '/m', $this->err, 'a problem line names the option');
    }

    public function testALanguageNoLongerReleasedIsNamedOnStandardError(): void
    {
        $this->hold();
        mkdir($this->root . '/public/spa', 0755, true);
        file_put_contents($this->root . '/public/spa/fr.json', '{"hello":"Bonjour"}');

        self::assertSame(0, $this->cli(['dump', '--config={config}', '--out=' . $this->root . '/public', '--bundle=spa']));
        self::assertStringContainsString('fr.json', $this->err);
        self::assertFileExists($this->root . '/public/spa/fr.json');
    }

    public function testHelpListsEveryCommandAndTheDumpExitCodes(): void
    {
        self::assertSame(0, $this->cli(['--help']));
        foreach (['refresh', 'status', 'export', 'dump', '--bundle'] as $word) {
            self::assertStringContainsString($word, $this->out);
        }
        self::assertMatchesRegularExpression('/dump.*\n(.*\n)*.*4/', $this->out);
    }
}
