<?php declare(strict_types=1);

namespace App\Criticalmass\TextParser;

use App\Criticalmass\TextParser\Markdown\ForeignImageProcessor;
use App\Criticalmass\TextParser\TextCache\TextCacheInterface;
use League\CommonMark\ConverterInterface;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkProcessor;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\MarkdownConverter;

class CriticalParser implements TextParserInterface
{
    private const int MAX_NESTING_LEVEL = 20;
    private const int MAX_DELIMITERS_PER_LINE = 1000;

    private readonly ConverterInterface $converter;

    public function __construct(
        private readonly TextCacheInterface $textCache
    ) {
        $this->configure();
    }

    protected function configure(): void
    {
        $config = [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            // Der Aufwand waechst mit der Verschachtelung; so tief schachtelt niemand
            // Zitate oder Listen. Was darueber liegt, bleibt als Text stehen.
            'max_nesting_level' => self::MAX_NESTING_LEVEL,
            'max_delimiters_per_line' => self::MAX_DELIMITERS_PER_LINE,
            'external_link' => [
                'internal_hosts' => '/\\A' . ForeignImageProcessor::OWN_HOST_PATTERN . '\\z/i',
                'nofollow' => ExternalLinkProcessor::APPLY_EXTERNAL,
                'noopener' => ExternalLinkProcessor::APPLY_EXTERNAL,
                'noreferrer' => ExternalLinkProcessor::APPLY_NONE,
            ],
        ];

        $environment = new Environment($config);

        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new ExternalLinkExtension());

        // Vor dem ExternalLinkProcessor (-50), damit auch aus Bildern entstandene Links
        // ihr rel-Attribut bekommen.
        $environment->addEventListener(DocumentParsedEvent::class, new ForeignImageProcessor(), -40);

        $this->converter = new MarkdownConverter($environment);
    }

    public function parse(string $text): string
    {
        if ($this->textCache->has($text)) {
            $cached = $this->textCache->get($text);
            return is_string($cached) ? $cached : $cached->getContent();
        }

        $content = $this->parseWithoutCache($text);

        $this->textCache->set($text, $content);

        return $content;
    }

    public function parseWithoutCache(string $text): string
    {
        return $this->converter->convert($text)->getContent();
    }
}
