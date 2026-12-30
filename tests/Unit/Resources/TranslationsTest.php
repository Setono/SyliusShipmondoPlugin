<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\Resources;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\Loader\YamlFileLoader;

/**
 * English is the source, and the translator falls back to it, so a key a locale's file lacks shows in English instead
 * of failing anywhere
 */
final class TranslationsTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/../../../src/Resources/translations';

    /**
     * The Nordic, large EU and other common Sylius locales of the plugin skeleton's translation convention
     */
    private const LOCALES = ['da', 'sv', 'no', 'fi', 'de', 'fr', 'es', 'it', 'nl', 'pl', 'pt', 'cs', 'hu', 'ro', 'uk'];

    /**
     * @test
     */
    public function it_ships_each_domain_in_english_and_in_each_locale_and_nothing_else(): void
    {
        $expected = [];
        foreach (self::domains() as $domain) {
            foreach (['en', ...self::LOCALES] as $locale) {
                $expected[] = self::file($domain, $locale);
            }
        }

        $files = glob(self::DIRECTORY . '/*');
        self::assertIsArray($files);
        $files = array_map(basename(...), $files);

        self::assertSame([], array_values(array_diff($expected, $files)), 'These files are missing');
        self::assertSame([], array_values(array_diff($files, $expected)), 'These files are not a domain of English in a locale of the convention');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLocaleFiles(): iterable
    {
        foreach (self::domains() as $domain) {
            foreach (self::LOCALES as $locale) {
                yield self::file($domain, $locale) => [$domain, $locale];
            }
        }
    }

    /**
     * @test
     *
     * @dataProvider provideLocaleFiles
     */
    public function it_has_the_keys_of_english_in_the_order_of_english(string $domain, string $locale): void
    {
        $file = self::file($domain, $locale);
        $english = array_keys(self::messages($domain, 'en'));
        $translated = array_keys(self::messages($domain, $locale));

        self::assertSame([], array_values(array_diff($english, $translated)), sprintf('%s lacks these keys of English', $file));
        self::assertSame([], array_values(array_diff($translated, $english)), sprintf('%s has these keys English lacks', $file));
        self::assertSame($english, $translated, sprintf('%s has the keys of English in another order', $file));
    }

    /**
     * @test
     *
     * @dataProvider provideLocaleFiles
     */
    public function it_translates_each_message_and_keeps_the_parts_english_keeps_untranslated(string $domain, string $locale): void
    {
        $file = self::file($domain, $locale);
        $translated = self::messages($domain, $locale);

        foreach (self::messages($domain, 'en') as $key => $message) {
            if (!isset($translated[$key])) {
                continue;
            }

            self::assertNotSame('', trim($translated[$key]), sprintf('%s in %s is empty', $key, $file));
            self::assertSame(
                self::untranslatedParts($message),
                self::untranslatedParts($translated[$key]),
                sprintf('%s in %s changes the placeholders, HTML, environment variables or command names of English', $key, $file),
            );
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providePluralMessages(): iterable
    {
        foreach (self::domains() as $domain) {
            foreach (self::messages($domain, 'en') as $key => $message) {
                if (!str_contains($message, '%count%')) {
                    continue;
                }

                foreach (self::LOCALES as $locale) {
                    yield sprintf('%s: %s', self::file($domain, $locale), $key) => [$domain, $locale, $key];
                }
            }
        }
    }

    /**
     * A locale with more plural forms than English needs them as Symfony's standard rules, in its own order, which
     * the intervals English uses can't express
     *
     * @test
     *
     * @dataProvider providePluralMessages
     */
    public function it_has_a_plural_form_for_each_count_english_has_one_for_and_states_the_count_where_english_does(string $domain, string $locale, string $key): void
    {
        $file = self::file($domain, $locale);
        $english = self::messages($domain, 'en')[$key];
        $translated = self::messages($domain, $locale)[$key] ?? null;
        self::assertIsString($translated, sprintf('%s lacks %s', $file, $key));

        foreach ([...range(0, 30), ...range(100, 125)] as $count) {
            $englishText = self::pluralize($english, $count, 'en');
            if (null === $englishText) {
                continue;
            }

            $text = self::pluralize($translated, $count, $locale);
            self::assertNotNull($text, sprintf('%s in %s has no plural form for %d', $key, $file, $count));

            $countPattern = sprintf('/(?<!\d)%d(?!\d)/', $count);
            if (1 === preg_match($countPattern, $englishText)) {
                self::assertMatchesRegularExpression($countPattern, $text, sprintf('%s in %s leaves out the count %d', $key, $file, $count));
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function domains(): array
    {
        $files = glob(self::DIRECTORY . '/*.en.yaml');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        return array_map(static fn (string $file): string => basename($file, '.en.yaml'), $files);
    }

    private static function file(string $domain, string $locale): string
    {
        return sprintf('%s.%s.yaml', $domain, $locale);
    }

    /**
     * @return array<string, string> the messages by their full key, in the file's order
     */
    private static function messages(string $domain, string $locale): array
    {
        $file = self::DIRECTORY . '/' . self::file($domain, $locale);
        self::assertFileExists($file);

        $messages = [];
        foreach ((new YamlFileLoader())->load($file, $locale, $domain)->all($domain) as $key => $message) {
            self::assertIsString($message, (string) $key);
            $messages[(string) $key] = $message;
        }

        return $messages;
    }

    /**
     * The message's %placeholders%, HTML tags (with their links), environment variable names and console command names,
     * each once and sorted, since a translation may reorder them and a plural form repeats them
     *
     * @return list<string>
     */
    private static function untranslatedParts(string $message): array
    {
        preg_match_all('/%\w+%|<[^>]+>|\b[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+\b|\b[a-z]+(?::[a-z-]+)+/', $message, $matches);
        $parts = array_values(array_unique($matches[0]));
        sort($parts);

        return $parts;
    }

    /**
     * The message as the translator renders it for the count, or null when it has no plural form for it
     */
    private static function pluralize(string $message, int $count, string $locale): ?string
    {
        try {
            return (new IdentityTranslator())->trans($message, ['%count%' => $count], null, $locale);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
