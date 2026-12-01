<?php

declare(strict_types=1);

namespace ZuidWest\Poll\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use ZuidWest\Poll\Frontend\PollRenderer;
use ZuidWest\Poll\PostType\PollPostType;
use ZuidWest\Poll\Support\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WP_Post;

final class PollRendererTest extends TestCase
{
    private const POLL_ID = 42;

    /**
     * State registered via wp_interactivity_state() during the last render.
     *
     * @var array<string, mixed>
     */
    private array $interactivityState = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('__')->returnArg();
        Functions\when('wp_strip_all_tags')->alias(static fn (string $text): string => trim(strip_tags($text)));
        Functions\when('esc_html')->alias(
            static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
        Functions\when('esc_attr')->alias(
            static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
        Functions\when('esc_url_raw')->returnArg();
        Functions\when('number_format_i18n')->alias(static fn (int $n): string => number_format($n, 0, ',', '.'));
        Functions\when('_n')->alias(static fn (string $single, string $plural, int $n): string => $n === 1 ? $single : $plural);
        Functions\when('error_log')->justReturn(true);
        Functions\when('esc_html_e')->alias(static function (string $text): void {
            echo esc_html($text);
        });
        Functions\when('esc_attr_e')->alias(static function (string $text): void {
            echo esc_attr($text);
        });
        Functions\when('rest_url')->alias(static fn (string $path): string => 'https://example.test/wp-json/' . $path);
        Functions\when('wp_interactivity_state')->alias(
            function (string $namespace, array $state = []): void {
                $this->interactivityState = $state;
            }
        );
        Functions\when('wp_interactivity_data_wp_context')->alias(
            static fn (array $context): string => 'data-wp-context="' . htmlspecialchars(
                (string) json_encode($context),
                ENT_QUOTES
            ) . '"'
        );
        Functions\when('wp_unique_id')->justReturn('zw-poll-42-test');
        Functions\when('_prime_post_caches')->justReturn(null);
        Functions\when('get_post_status')->justReturn('inherit');
        Functions\when('get_option')->alias(
            static fn (string $option, mixed $default = []): mixed => $default
        );
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function poll(): WP_Post
    {
        $poll = new WP_Post();
        $poll->ID = self::POLL_ID;
        $poll->post_type = PollPostType::POST_TYPE;
        $poll->post_status = 'publish';

        return $poll;
    }

    /**
     * Render a published poll with controlled content.
     *
     * @param string                                              $status           Poll status.
     * @param string                                              $question         Post title (the poll question).
     * @param mixed                                               $options          Stored poll options.
     * @param array{counts: array<string, int>, total: int}|null $aggregate Stored public aggregate.
     * @param string                                              $total_visibility Per-poll visibility policy.
     * @param int                                                 $closes_at        Optional closing timestamp.
     */
    private function renderPoll(
        string $status,
        string $question = 'Wat kies jij?',
        mixed $options = [
            ['id' => 'opt-a', 'label' => 'Optie A'],
            ['id' => 'opt-b', 'label' => 'Optie B'],
        ],
        ?array $aggregate = null,
        string $total_visibility = PollPostType::TOTAL_VISIBILITY_SHOW,
        int $closes_at = 0
    ): string {
        $poll = $this->poll();
        $poll->post_title = $question;
        $aggregate ??= [
            'counts' => ['opt-a' => 2, 'opt-b' => 1],
            'total' => 3,
        ];
        Functions\when('get_post')->justReturn($poll);
        Functions\when('get_post_meta')->alias(
            static function (int $post_id, string $key) use ($status, $options, $aggregate, $total_visibility, $closes_at): mixed {
                return match ($key) {
                    PollPostType::META_OPTIONS => $options,
                    PollPostType::META_STATUS => $status,
                    PollPostType::META_AGGREGATE => $aggregate,
                    PollPostType::META_TOTAL_VISIBILITY => $total_visibility,
                    PollPostType::META_CLOSES_AT => $closes_at,
                    default => '',
                };
            }
        );

        return PollRenderer::render(self::POLL_ID);
    }

    #[Test]
    public function open_poll_displays_its_deadline_but_closed_poll_does_not(): void
    {
        Functions\when('get_option')->alias(
            static fn (string $key, mixed $default = false): mixed => match ($key) {
                'date_format' => 'd-m-Y',
                'time_format' => 'H:i',
                default => $default,
            }
        );
        Functions\when('wp_date')->justReturn('23-07-2026 14:30');

        $open = $this->renderPoll('open', closes_at: 1784809800);
        $this->assertStringContainsString('Stemmen kan tot 23-07-2026 14:30', $open);
        $this->assertStringContainsString('zw-poll__deadline', $open);

        $closed = $this->renderPoll('closed', closes_at: 1784809800);
        $this->assertStringNotContainsString('Stemmen kan tot', $closed);
    }

    #[Test]
    public function total_threshold_and_per_poll_overrides_share_server_derived_state(): void
    {
        Functions\when('get_option')->alias(
            static fn (string $option, mixed $default = []): mixed => $option === Settings::OPTION
                ? ['total_min_votes' => 3]
                : $default
        );

        $below = $this->renderPoll(
            'open',
            aggregate: ['counts' => ['opt-a' => 1, 'opt-b' => 1], 'total' => 2],
            total_visibility: PollPostType::TOTAL_VISIBILITY_DEFAULT
        );
        $this->assertFalse($this->evaluateDerivedState('showTotalCount', $this->rootContext($below)));
        $this->assertStringContainsString('data-wp-bind--hidden="!state.showTotalCount"', $below);

        $at_threshold = $this->renderPoll(
            'open',
            aggregate: ['counts' => ['opt-a' => 2, 'opt-b' => 1], 'total' => 3],
            total_visibility: PollPostType::TOTAL_VISIBILITY_DEFAULT
        );
        $this->assertTrue($this->evaluateDerivedState('showTotalCount', $this->rootContext($at_threshold)));

        $forced = $this->renderPoll(
            'open',
            aggregate: ['counts' => [], 'total' => 0],
            total_visibility: PollPostType::TOTAL_VISIBILITY_SHOW
        );
        $this->assertTrue($this->evaluateDerivedState('showTotalCount', $this->rootContext($forced)));

        $hidden = $this->renderPoll(
            'closed',
            total_visibility: PollPostType::TOTAL_VISIBILITY_HIDE
        );
        $this->assertStringContainsString('Einduitslag', $hidden);
        $this->assertStringNotContainsString('class="zw-poll__total"', $hidden);
        $this->assertArrayNotHasKey('i18n', $this->interactivityState);
    }

    /**
     * Return the root interactivity context rendered on the poll wrapper.
     *
     * @return array<string, mixed>
     */
    private function rootContext(string $html): array
    {
        $this->assertSame(1, preg_match('/data-wp-context="([^"]+)"/', $html, $match));
        $context = json_decode(htmlspecialchars_decode($match[1], ENT_QUOTES), true);
        $this->assertIsArray($context);

        return $context;
    }

    #[Test]
    public function complete_images_render_as_clickable_cards_and_result_images(): void
    {
        Functions\when('wp_attachment_is_image')->justReturn(true);
        Functions\when('wp_get_attachment_image')->alias(
            static fn (int $id, string $size, bool $icon, array $attrs): string => sprintf(
                '<img class="%s" src="image-%d.jpg" alt="%s" loading="%s">',
                $attrs['class'],
                $id,
                $attrs['alt'],
                $attrs['loading']
            )
        );

        $html = $this->renderPoll('open', options: [
            ['id' => 'opt-a', 'label' => 'Optie A', 'imageId' => 101],
            ['id' => 'opt-b', 'label' => 'Optie B', 'imageId' => 102],
        ]);

        $this->assertStringContainsString('class="zw-poll not-prose zw-poll--images"', $html);
        // style.css derives the column count from the option count.
        $this->assertStringContainsString('data-option-count="2"', $html);
        // One image per option in the form and again in the results; images
        // are decorative (the label names the option) and lazy-loaded.
        $this->assertSame(4, substr_count($html, 'class="zw-poll__image"'));
        $this->assertSame(4, substr_count($html, 'alt="" loading="lazy"'));
        $this->assertMatchesRegularExpression(
            '/class="zw-poll__option".*class="zw-poll__media".*type="radio".*Optie A/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/class="zw-poll__bar".*class="zw-poll__media".*zw-poll__bar-label/s',
            $html
        );
    }

    #[Test]
    public function partial_or_stale_images_fall_back_to_the_text_layout(): void
    {
        Functions\when('wp_attachment_is_image')->alias(static fn (int $id): bool => $id === 101);
        Functions\expect('wp_get_attachment_image')->never();

        foreach ([
            [
                ['id' => 'opt-a', 'label' => 'A', 'imageId' => 101],
                ['id' => 'opt-b', 'label' => 'B', 'imageId' => 0],
            ],
            [
                ['id' => 'opt-a', 'label' => 'A', 'imageId' => 101],
                ['id' => 'opt-b', 'label' => 'B', 'imageId' => 999],
            ],
        ] as $options) {
            $html = $this->renderPoll('open', options: $options);
            $this->assertStringNotContainsString('zw-poll--images', $html);
            $this->assertStringNotContainsString('zw-poll__media', $html);
        }
    }

    #[Test]
    public function trashed_image_falls_back_to_the_text_layout(): void
    {
        Functions\when('get_post_status')->alias(static fn (int $id): string => $id === 102 ? 'trash' : 'inherit');
        Functions\when('wp_attachment_is_image')->justReturn(true);
        Functions\expect('wp_get_attachment_image')->never();

        $html = $this->renderPoll('open', options: [
            ['id' => 'opt-a', 'label' => 'A', 'imageId' => 101],
            ['id' => 'opt-b', 'label' => 'B', 'imageId' => 102],
        ]);

        $this->assertStringNotContainsString('zw-poll--images', $html);
        $this->assertStringNotContainsString('zw-poll__media', $html);
    }

    /**
     * Evaluate derived state the way server directive processing does.
     *
     * @param string               $key     Derived state key.
     * @param array<string, mixed> $context Directive context for the element.
     */
    private function evaluateDerivedState(string $key, array $context): mixed
    {
        $closure = $this->interactivityState[$key] ?? null;
        $this->assertIsCallable($closure, "state.{$key} must be a derived-state closure");
        Functions\when('wp_interactivity_get_context')->justReturn($context);

        return $closure();
    }

    /**
     * Render a poll that readers must not see while controlling editor permissions.
     *
     * @param string $state    'incomplete' (published, question/options as given), 'missing' or 'unpublished'.
     * @param string $question Poll question for incomplete polls.
     * @param mixed  $options  Stored poll options for incomplete polls.
     */
    private function renderUnrenderablePoll(string $state, bool $can_edit, string $question = '', mixed $options = []): string
    {
        Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_posts' && $can_edit);
        if ($state === 'incomplete') {
            return $this->renderPoll('open', $question, $options);
        }

        $poll = match ($state) {
            'missing' => null,
            'unpublished' => $this->poll(),
        };
        if ($poll !== null) {
            $poll->post_status = 'draft';
        }
        Functions\when('get_post')->justReturn($poll);

        return PollRenderer::render(self::POLL_ID);
    }

    #[Test]
    public function closed_poll_renders_final_results_without_voting_controls(): void
    {
        $html = $this->renderPoll('closed');

        $this->assertStringContainsString('zw-poll--closed', $html);
        $this->assertStringContainsString('class="zw-poll__closed"', $html);
        $this->assertStringContainsString('Gesloten', $html);
        $this->assertStringContainsString('class="zw-poll__final"', $html);
        $this->assertStringContainsString('Einduitslag', $html);
        $this->assertStringContainsString('class="zw-poll__total"', $html);
        // Directive processing hides the form via state.showResults; the
        // derived-state tests cover the closure's closed-poll value.
        $this->assertStringContainsString('data-wp-bind--hidden="state.showResults"', $html);
        $this->assertStringNotContainsString('zw-poll__voted', $html);
        $this->assertStringNotContainsString('Gestemd', $html);
        $this->assertStringNotContainsString('zw-poll__status-badge', $html);
    }

    #[Test]
    public function open_poll_renders_the_vote_form_and_hidden_results(): void
    {
        $html = $this->renderPoll('open');

        $this->assertStringNotContainsString('zw-poll--closed', $html);
        $this->assertStringNotContainsString('zw-poll__voted', $html);
        $this->assertSame('', $this->rootContext($html)['votedOptionId'] ?? null);
        $this->assertStringContainsString('data-wp-class--is-selected="state.isVotedOption"', $html);
        $this->assertStringContainsString('data-wp-bind--hidden="!state.isVotedOption"', $html);
        $this->assertStringContainsString('Gestemd', $html);
        $this->assertStringContainsString('data-wp-bind--hidden="!state.showResults"', $html);
        $this->assertStringNotContainsString('class="zw-poll__closed"', $html);
        $this->assertStringNotContainsString('class="zw-poll__final"', $html);
        $this->assertStringNotContainsString('Einduitslag', $html);
        $this->assertStringNotContainsString('zw-poll__status-badge', $html);
    }

    #[Test]
    public function open_poll_keeps_the_total_count_inside_the_results_region(): void
    {
        $html = $this->renderPoll(
            'open',
            aggregate: [
                'counts' => ['opt-a' => 2711, 'opt-b' => 0],
                'total' => 2711,
            ]
        );

        $context = $this->rootContext($html);

        $this->assertStringContainsString('class="zw-poll__total"', $html);
        $this->assertSame(
            'Totaal aantal stemmen: 2.711',
            $this->evaluateDerivedState('totalText', $context)
        );
        $this->assertSame(
            '100%',
            $this->evaluateDerivedState('barText', array_merge($context, ['optionId' => 'opt-a']))
        );
    }

    #[Test]
    public function open_poll_with_hidden_total_omits_the_total_line(): void
    {
        $html = $this->renderPoll('open', total_visibility: PollPostType::TOTAL_VISIBILITY_HIDE);
        $context = $this->rootContext($html);

        $this->assertStringNotContainsString('zw-poll__total', $html);
        $this->assertStringNotContainsString('Totaal aantal stemmen', $html);
        // Hiding the total is presentation-only; view.js still needs aggregate
        // state to update percentage bars immediately after a vote.
        $this->assertSame(3, $context['total'] ?? null);
        $this->assertStringNotContainsString('zw-poll__results-foot', $html);
        $this->assertStringContainsString('zw-poll__results', $html);
    }

    #[Test]
    public function closed_poll_with_hidden_total_keeps_the_final_label(): void
    {
        $html = $this->renderPoll('closed', total_visibility: PollPostType::TOTAL_VISIBILITY_HIDE);

        $this->assertStringNotContainsString('zw-poll__total', $html);
        $this->assertStringNotContainsString('Totaal aantal stemmen', $html);
        $this->assertStringContainsString('zw-poll__results-foot', $html);
        $this->assertStringContainsString('Einduitslag', $html);
    }

    #[Test]
    public function derived_state_fills_the_directive_bound_markup_for_open_polls(): void
    {
        $html = $this->renderPoll('open');
        $context = $this->rootContext($html);
        $bar_context = array_merge($context, ['optionId' => 'opt-a']);

        // Server directive processing writes these values into the markup;
        // tests/playwright/ssr-no-js.spec.ts asserts the processed result.
        $this->assertFalse($this->evaluateDerivedState('showResults', $context));
        $this->assertTrue($this->evaluateDerivedState('cannotSubmit', $context));
        $this->assertSame('67%', $this->evaluateDerivedState('barText', $bar_context));
        $this->assertSame('width: 67%', $this->evaluateDerivedState('barFillStyle', $bar_context));
        $this->assertSame('Totaal aantal stemmen: 3', $this->evaluateDerivedState('totalText', $context));
    }

    #[Test]
    public function derived_state_hides_the_form_and_shows_results_for_closed_polls(): void
    {
        $html = $this->renderPoll('closed');
        $context = $this->rootContext($html);

        $this->assertTrue($this->evaluateDerivedState('showResults', $context));
        $this->assertTrue($this->evaluateDerivedState('cannotSubmit', $context));
    }

    #[Test]
    public function derived_state_handles_zero_totals_without_division_errors(): void
    {
        // The render only registers the closures; the zero totals under test
        // come from the directive context below.
        $this->renderPoll('open');

        $context = ['counts' => [], 'total' => 0, 'optionId' => 'opt-a'];

        $this->assertSame('0%', $this->evaluateDerivedState('barText', $context));
        $this->assertSame('width: 0%', $this->evaluateDerivedState('barFillStyle', $context));
        $this->assertSame('Totaal aantal stemmen: 0', $this->evaluateDerivedState('totalText', $context));
    }

    #[Test]
    public function poll_root_is_a_labelled_aside(): void
    {
        $html = $this->renderPoll('open');

        $this->assertMatchesRegularExpression('/^<aside\s/', $html);
        $this->assertStringContainsString('aria-labelledby="zw-poll-42-test-question"', $html);
        $this->assertStringContainsString('id="zw-poll-42-test-question"', $html);
        $this->assertStringNotContainsString('<section', $html);
    }

    #[Test]
    public function poll_with_two_valid_options_and_junk_rows_still_renders(): void
    {
        $html = $this->renderPoll('open', 'Wat kies jij?', [
            ['id' => 'opt-a', 'label' => 'Optie A'],
            'not-an-option',
            ['id' => 123, 'label' => 'Numeric id'],
            ['id' => 'opt-empty', 'label' => '  '],
            ['id' => 'opt-label-bad', 'label' => false],
            ['id' => 'opt-b', 'label' => 'Optie B'],
        ]);

        $this->assertStringContainsString('Wat kies jij?', $html);
        $this->assertStringContainsString('Optie A', $html);
        $this->assertStringContainsString('Optie B', $html);
        $this->assertStringNotContainsString('zw-poll--incomplete', $html);
        $this->assertStringNotContainsString('Numeric id', $html);
        $this->assertSame(2, substr_count($html, 'class="zw-poll__option-label"'));
    }

    #[Test]
    public function title_markup_is_stripped_before_rendering_the_question(): void
    {
        $html = $this->renderPoll('open', '<em>Wat vind je?</em>');

        $this->assertStringContainsString('Wat vind je?', $html);
        $this->assertStringNotContainsString('<em>', $html);
        $this->assertStringNotContainsString('&lt;em&gt;', $html);
    }

    #[Test]
    public function comparison_signs_in_questions_render_without_double_encoding(): void
    {
        $html = $this->renderPoll('open', 'Is 1 < 2 en 3 > 2?');

        $this->assertStringContainsString('Is 1 &lt; 2 en 3 &gt; 2?', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
        $this->assertStringNotContainsString('&amp;gt;', $html);
    }

    /**
     * @return array<string, array{string, string, mixed}>
     */
    public static function pollsReadersMustNotSee(): array
    {
        $two_options = [
            ['id' => 'opt-a', 'label' => 'Optie A'],
            ['id' => 'opt-b', 'label' => 'Optie B'],
        ];

        return [
            'published poll without question' => ['incomplete', '', $two_options],
            'published poll with markup-only question' => ['incomplete', '<em></em>', $two_options],
            'published poll without options' => ['incomplete', 'Wat kies jij?', []],
            'published poll with one option' => ['incomplete', 'Wat kies jij?', [['id' => 'opt-a', 'label' => 'Optie A']]],
            'published poll with non-array options' => ['incomplete', 'Wat kies jij?', 'not-an-array'],
            'published poll with blank option row' => ['incomplete', 'Wat kies jij?', [
                ['id' => 'opt-a', 'label' => 'Optie A'],
                ['id' => 'opt-b', 'label' => '   '],
            ]],
            'missing poll' => ['missing', '', []],
            'unpublished poll' => ['unpublished', '', []],
        ];
    }

    #[Test]
    #[DataProvider('pollsReadersMustNotSee')]
    public function unrenderable_poll_renders_nothing_publicly(string $state, string $question, mixed $options): void
    {
        $this->assertSame('', $this->renderUnrenderablePoll($state, false, $question, $options));
    }

    /**
     * @return array<string, array{string, mixed, string, string}>
     */
    public static function editorPlaceholders(): array
    {
        return [
            'incomplete poll' => ['incomplete', [['id' => 'opt-a', 'label' => 'Optie A']], 'zw-poll--incomplete', 'Poll onvolledig'],
            'missing poll' => ['missing', [], 'zw-poll--missing', 'Poll niet beschikbaar'],
            'unpublished poll' => ['unpublished', [], 'zw-poll--missing', 'Poll niet beschikbaar'],
        ];
    }

    #[Test]
    #[DataProvider('editorPlaceholders')]
    public function editors_see_a_placeholder_for_unrenderable_polls(string $state, mixed $options, string $class, string $text): void
    {
        $html = $this->renderUnrenderablePoll($state, true, 'Wat kies jij?', $options);

        $this->assertStringContainsString($class, $html);
        $this->assertStringContainsString($text, $html);
    }
}
