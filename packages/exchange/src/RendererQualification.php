<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Exchange;

use Packman\Attributes\Api;

/**
 * Qualification manifest validator comparing engine, template, font set,
 * and profile digests against the current runtime environment.
 *
 * Returns empty version strings on any mismatch so the host suspends the profile
 * before launching a conversion job.
 */
#[Api(since: '1.0')]
final readonly class RendererQualification
{
    /**
     * @param array<string, string> $fontDigests family => sha256
     */
    public function __construct(
        public string $profileId,
        public string $locale,
        public string $engineName,
        public string $engineVersion,
        public string $engineBuildSha256,
        public string $templateVersion,
        public string $templateSha256,
        public array $fontDigests,
        public string $status = 'pending_reference',
        public ?string $corpusReference = null,
    ) {}

    /**
     * @param array<string, mixed> $manifest
     */
    public static function fromManifest(array $manifest, string $profileId): ?self
    {
        $engine = $manifest['engine'] ?? null;
        $profiles = $manifest['profiles'] ?? null;
        if (!is_array($engine) || !is_array($profiles)) {
            return null;
        }

        foreach ($profiles as $profile) {
            if (!is_array($profile) || ($profile['id'] ?? null) !== $profileId) {
                continue;
            }

            $fonts = [];
            $rawFonts = is_array($profile['fonts'] ?? null) ? $profile['fonts'] : [];
            foreach ($rawFonts as $font) {
                if (is_array($font) && is_string($font['family'] ?? null) && is_string($font['sha256'] ?? null)) {
                    $fonts[$font['family']] = strtolower($font['sha256']);
                }
            }

            return new self(
                profileId: $profileId,
                locale: is_string($profile['locale'] ?? null) ? $profile['locale'] : '',
                engineName: is_string($engine['name'] ?? null) ? $engine['name'] : '',
                engineVersion: is_string($engine['version'] ?? null) ? $engine['version'] : '',
                engineBuildSha256: strtolower(is_string($engine['buildSha256'] ?? null) ? $engine['buildSha256'] : ''),
                templateVersion: is_string($profile['templateVersion'] ?? null) ? $profile['templateVersion'] : '',
                templateSha256: strtolower(is_string($profile['templateSha256'] ?? null) ? $profile['templateSha256'] : ''),
                fontDigests: $fonts,
                status: is_string($profile['status'] ?? null) ? $profile['status'] : 'pending_reference',
                corpusReference: isset($profile['corpusReference']) && is_string($profile['corpusReference'])
                    ? $profile['corpusReference']
                    : null,
            );
        }

        return null;
    }

    /**
     * Verify this qualification profile against actual environment digests.
     *
     * @param  array<string, string> $environmentFonts family => sha256
     * @return list<string>          mismatch codes (empty when qualified and matching)
     */
    public function verify(
        string $environmentEngineBuildSha256,
        string $environmentTemplateSha256,
        array $environmentFonts,
        ?string $environmentLocale = null,
    ): array {
        $mismatches = [];

        if ($this->status !== 'qualified') {
            $mismatches[] = 'profile_not_qualified:'.$this->status;
        }

        if (!hash_equals($this->engineBuildSha256, strtolower($environmentEngineBuildSha256))) {
            $mismatches[] = 'engine_build_mismatch';
        }

        if (!hash_equals($this->templateSha256, strtolower($environmentTemplateSha256))) {
            $mismatches[] = 'template_digest_mismatch';
        }

        if ($environmentLocale !== null && $environmentLocale !== $this->locale) {
            $mismatches[] = 'locale_mismatch';
        }

        foreach ($this->fontDigests as $family => $expectedSha) {
            $actual = $environmentFonts[$family] ?? null;
            if (!is_string($actual) || !hash_equals($expectedSha, strtolower($actual))) {
                $mismatches[] = 'font_digest_mismatch:'.$family;
            }
        }

        return $mismatches;
    }

    public function isValidVersionString(string $version): bool
    {
        $trimmed = trim($version);

        return $trimmed !== ''
            && strlen($trimmed) <= 128
            && preg_match('/[\x00-\x1f]/', $trimmed) === 0;
    }

    /**
     * @param array<string, string> $environmentFonts
     */
    public function converterVersionFor(
        string $environmentEngineBuildSha256,
        string $environmentTemplateSha256,
        array $environmentFonts,
        ?string $environmentLocale = null,
    ): string {
        if ($this->verify($environmentEngineBuildSha256, $environmentTemplateSha256, $environmentFonts, $environmentLocale) !== []) {
            return '';
        }

        $version = $this->engineName.'/'.$this->engineVersion.'+'.$this->profileId;

        return $this->isValidVersionString($version) ? $version : '';
    }

    /**
     * @param array<string, string> $environmentFonts
     */
    public function templateVersionFor(
        string $environmentEngineBuildSha256,
        string $environmentTemplateSha256,
        array $environmentFonts,
        ?string $environmentLocale = null,
    ): string {
        if ($this->verify($environmentEngineBuildSha256, $environmentTemplateSha256, $environmentFonts, $environmentLocale) !== []) {
            return '';
        }

        return $this->isValidVersionString($this->templateVersion) ? $this->templateVersion : '';
    }
}
