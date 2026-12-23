<?php
// Standalone control-flow regression test. Stub n-gram scores are intentional:
// run the installed detector separately for real language accuracy.
namespace LanguageDetection {
    class Language {
        public function detect(string $text): self { $this->text = $text; return $this; }
        private string $text;
        public function limit(int $offset, int $length): self { return $this; }
        public function close(): array {
            if (str_contains($this->text, 'English')) return ['en' => .72, 'de' => .48];
            if (str_contains($this->text, 'português')) return ['pt' => .75, 'es' => .53];
            return ['en' => .52, 'de' => .51];
        }
    }
}
namespace Flarum\Settings { interface SettingsRepositoryInterface {} }
namespace {
    require __DIR__ . '/../src/Service/ContentProtector.php';
    require __DIR__ . '/../src/Service/SourceLanguage.php';
    require __DIR__ . '/../src/Service/Engine/EngineInterface.php';
    require __DIR__ . '/../src/Service/TranslationService.php';
    use aniNya\I18n\Service\SourceLanguage;
    use aniNya\I18n\Service\TranslationService;
    use aniNya\I18n\Service\Engine\EngineInterface;
    function check(bool $ok, string $message): void { if (!$ok) throw new \RuntimeException($message); }
    class FakeEngine implements EngineInterface {
        public int $calls = 0;
        public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string { $this->calls++; return 'Translated: ' . $text; }
        public function getName(): string { return 'fake'; }
    }
    class TestService extends TranslationService {
        public function __construct(public FakeEngine $fake) { parent::__construct(new class implements \Flarum\Settings\SettingsRepositoryInterface {}); }
        protected function getEngine(): EngineInterface { return $this->fake; }
    }
    $service = new TestService(new FakeEngine());
    $text = '<p>This is a complete English sentence.</p>';
    check($service->translateText($text, 'en-US') === null, 'same language should skip');
    check($service->translate(1, 'post_1', $text, 'en') === null, 'persisted path must skip before DB access');
    check($service->fake->calls === 0, 'no provider calls for matching content');
    check($service->translateText('Isto é um texto em português.', 'pt_BR') === null, 'regional Portuguese');
    check($service->translateText('Welcome', 'en', 'en') === null, 'explicit source hint');
    check($service->translateText($text, 'es') !== null && $service->fake->calls === 1, 'foreign language still translated');
    check($service->translateText('Hello', 'en') !== null && $service->fake->calls === 2, 'ambiguous short text falls through');
    check(!SourceLanguage::same('zh-Hans', 'zh-TW'), 'Chinese script variants must differ');
    check(SourceLanguage::detect('<p>English text for the forum.</p><code>português</code>') === 'en', 'ignore code');
    check(SourceLanguage::detect('An ambiguous multilingual phrase') === null, 'low margin not skipped');
    echo "PHP same-language control-flow tests passed.\n";
}
