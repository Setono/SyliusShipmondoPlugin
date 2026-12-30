<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\Resources;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Yaml\Yaml;

/**
 * English is the source, and the translator falls back to it, so a key a locale's file lacks shows in English instead
 * of failing anywhere. The domains are the English files, so a domain or a key added to English alone fails here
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
                $expected[] = sprintf('%s.%s.yaml', $domain, $locale);
            }
        }

        $files = glob(self::DIRECTORY . '/*');
        self::assertIsArray($files);
        $files = array_map(basename(...), $files);

        self::assertSame([], array_values(array_diff($expected, $files)), 'These files are missing');
        self::assertSame([], array_values(array_diff($files, $expected)), 'These files are no English domain in a locale of the convention');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDomainsAndLocales(): iterable
    {
        foreach (self::domains() as $domain) {
            foreach (self::LOCALES as $locale) {
                yield sprintf('%s.%s', $domain, $locale) => [$domain, $locale];
            }
        }
    }

    /**
     * @test
     *
     * @dataProvider provideDomainsAndLocales
     */
    public function it_translates_each_english_key_in_englishs_order_and_keeps_what_stays_as_in_english(string $domain, string $locale): void
    {
        $file = sprintf('%s.%s.yaml', $domain, $locale);
        $english = self::messages($domain, 'en');
        $translated = self::messages($domain, $locale);

        self::assertSame([], array_keys(array_diff_key($english, $translated)), sprintf('%s lacks these keys of English', $file));
        self::assertSame([], array_keys(array_diff_key($translated, $english)), sprintf('%s holds these keys English lacks', $file));
        self::assertSame(array_keys($english), array_keys($translated), sprintf('%s holds the keys of English in another order', $file));

        foreach ($english as $key => $message) {
            self::assertNotSame('', trim($translated[$key]), sprintf('%s in %s is empty', $key, $file));
            self::assertSame(
                self::untranslatedParts($message),
                self::untranslatedParts($translated[$key]),
                sprintf('%s in %s keeps the placeholders, HTML, environment variables and command names of English', $key, $file),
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
                    yield sprintf('%s.%s: %s', $domain, $locale, $key) => [$domain, $locale, $key];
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
    public function it_has_a_plural_form_for_every_count_english_has_one_for_and_states_the_count_where_english_does(string $domain, string $locale, string $key): void
    {
        $english = self::messages($domain, 'en')[$key];
        $translated = self::messages($domain, $locale)[$key] ?? null;
        self::assertIsString($translated, sprintf('%s.%s.yaml lacks %s', $domain, $locale, $key));

        foreach ([...range(0, 30), ...range(100, 125)] as $count) {
            $englishText = self::pluralize($english, $count, 'en');
            if (null === $englishText) {
                continue;
            }

            $text = self::pluralize($translated, $count, $locale);
            self::assertNotNull($text, sprintf('%s in %s.%s.yaml has no plural form for %d', $key, $domain, $locale, $count));

            $countPattern = sprintf('/(?<!\d)%d(?!\d)/', $count);
            if (1 === preg_match($countPattern, $englishText)) {
                self::assertMatchesRegularExpression($countPattern, $text, sprintf('%s in %s.%s.yaml states the count %d', $key, $domain, $locale, $count));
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

    /**
     * @return array<string, string> the messages by their full key
     */
    private static function messages(string $domain, string $locale): array
    {
        $file = sprintf('%s/%s.%s.yaml', self::DIRECTORY, $domain, $locale);
        self::assertFileExists($file);

        $messages = Yaml::parseFile($file);
        self::assertIsArray($messages, $file);

        return self::flatten($messages);
    }

    /**
     * @param array<array-key, mixed> $messages
     *
     * @return array<string, string>
     */
    private static function flatten(array $messages, string $prefix = ''): array
    {
        $flattened = [];
        foreach ($messages as $key => $message) {
            $key = $prefix . $key;

            if (is_array($message)) {
                $flattened += self::flatten($message, $key . '.');

                continue;
            }

            self::assertIsString($message, $key);
            $flattened[$key] = $message;
        }

        return $flattened;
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
