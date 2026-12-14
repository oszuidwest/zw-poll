<?php
/**
 * Classic edit form for poll content.
 *
 * @package ZW_Poll
 */

declare(strict_types=1);

namespace ZuidWest\Poll\Admin;

use ZuidWest\Poll\PostType\PollPostType;
use ZuidWest\Poll\Support\Settings;
use WP_Post;

/**
 * Manages poll fields on the classic edit screen; core saves the question as the title.
 */
final class PollEditForm
{
    private const NONCE_ACTION = 'zw_poll_edit_form';
    private const NONCE_FIELD = 'zw_poll_edit_form_nonce';

    /** Shape of a blank repeater row; mirrors PollPostType::options(). */
    private const EMPTY_ROW = ['id' => '', 'label' => '', 'imageId' => 0];

    /** Registers edit form hooks. */
    public function register(): void
    {
        // Registering at 9 (before PollMetaBoxes at 10) renders this box
        // first among boxes with the same meta-box priority.
        add_action('add_meta_boxes_' . PollPostType::POST_TYPE, [$this, 'addMetaBoxes'], 9);
        add_action('save_post_' . PollPostType::POST_TYPE, [$this, 'save']);
        add_filter('enter_title_here', [$this, 'titlePlaceholder'], 10, 2);
        add_action('admin_notices', [$this, 'renderIncompleteNotice']);
    }

    /** Adds the poll edit meta boxes. */
    public function addMetaBoxes(): void
    {
        add_meta_box(
            'zw-poll-options',
            __('Antwoorden', 'zw-poll'),
            [$this, 'renderOptions'],
            PollPostType::POST_TYPE,
            'normal',
            'high'
        );
        add_meta_box(
            'zw-poll-planning',
            __('Planning', 'zw-poll'),
            [$this, 'renderPlanning'],
            PollPostType::POST_TYPE,
            'side',
            'default'
        );
        add_meta_box(
            'zw-poll-display',
            __('Weergave', 'zw-poll'),
            [$this, 'renderDisplay'],
            PollPostType::POST_TYPE,
            'side',
            'default'
        );
    }

    /**
     * Presents the title field as the poll question.
     *
     * @param string  $placeholder Default title placeholder.
     * @param WP_Post $post        Post being edited.
     */
    public function titlePlaceholder(string $placeholder, WP_Post $post): string
    {
        return $post->post_type === PollPostType::POST_TYPE
            ? __('Vraag aan de lezer', 'zw-poll')
            : $placeholder;
    }

    /** Warns when a published poll is not renderable for readers. */
    public function renderIncompleteNotice(): void
    {
        // Only the post editor screen has the post type as its id; the list
        // table screen is 'edit-zw_poll'.
        if (get_current_screen()?->id !== PollPostType::POST_TYPE) {
            return;
        }

        $post = get_post();
        if (!$post instanceof WP_Post || $post->post_status !== 'publish') {
            return;
        }

        $options = PollPostType::options($post->ID);
        if (!PollPostType::isComplete($post->post_title, $options)) {
            printf(
                '<div class="notice notice-warning zw-poll-incomplete-notice"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %d: minimum number of answers. */
                    __(
                        'Deze poll is onvolledig en wordt niet aan lezers getoond. Geef de poll een vraag als titel en voeg minstens %d antwoorden toe.',
                        'zw-poll'
                    ),
                    PollPostType::MIN_OPTIONS
                ))
            );
            return;
        }

        if (array_filter(array_column($options, 'imageId')) !== [] && !PollPostType::hasCompleteImages($options)) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__('Afbeeldingen worden pas getoond als alle antwoorden een geldige afbeelding hebben.', 'zw-poll')
            );
        }
    }

    /**
     * Renders the answer options meta box.
     *
     * @param WP_Post $post Poll post.
     */
    public function renderOptions(WP_Post $post): void
    {
        $options = PollPostType::options($post->ID);
        while (count($options) < PollPostType::MIN_OPTIONS) {
            $options[] = self::EMPTY_ROW;
        }

        _prime_post_caches(array_filter(array_column($options, 'imageId')), false);

        // Every box this class renders emits the same nonce, so save() keeps
        // working when another plugin removes one of the boxes.
        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
        ?>
<fieldset
    class="zw-poll-edit-options"
    data-min="<?php echo esc_attr((string) PollPostType::MIN_OPTIONS); ?>"
    data-max="<?php echo esc_attr((string) PollPostType::MAX_OPTIONS); ?>"
>
    <legend class="screen-reader-text"><?php esc_html_e('Antwoorden', 'zw-poll'); ?></legend>
    <ol class="zw-poll-edit-options__list">
        <?php foreach ($options as $index => $opt) : ?>
            <?php $this->renderOptionRow((string) $index, $opt, (int) $index + 1); ?>
        <?php endforeach; ?>
    </ol>
    <button type="button" class="button zw-poll-edit-options__add">
        <?php esc_html_e('Antwoord toevoegen', 'zw-poll'); ?>
    </button>
    <p class="description">
        <?php
        echo esc_html(sprintf(
            /* translators: 1: minimum number of answers, 2: maximum number of answers, 3: maximum answer length. */
            __('Min. %1$d antwoorden, max. %2$d antwoorden, max. %3$d tekens per antwoord.', 'zw-poll'),
            PollPostType::MIN_OPTIONS,
            PollPostType::MAX_OPTIONS,
            PollPostType::MAX_OPTION_LEN
        ));
        ?>
    </p>
</fieldset>

<template class="zw-poll-edit-options__template">
    <?php
    // The row number is refreshed by admin.js as soon as a row is added.
    $this->renderOptionRow('__INDEX__', self::EMPTY_ROW, 1);
    ?>
</template>
        <?php
    }

    /**
     * Renders the display settings meta box.
     *
     * @param WP_Post $post Poll post.
     */
    public function renderDisplay(WP_Post $post): void
    {
        $visibility = PollPostType::totalVisibility($post->ID);
        $total_min_votes = Settings::get()['total_min_votes'];
        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
        ?>
<fieldset class="zw-poll-edit-display" aria-describedby="zw-poll-total-visibility-description">
    <legend><?php esc_html_e('Totaal aantal stemmen', 'zw-poll'); ?></legend>
    <div class="zw-poll-edit-display__options">
        <?php foreach (self::totalVisibilityLabels() as $value => $label) : ?>
            <label>
                <input
                    type="radio"
                    name="zw_poll_total_visibility"
                    value="<?php echo esc_attr($value); ?>"
                    <?php checked($visibility, $value); ?>
                >
                <?php echo esc_html($label); ?>
            </label>
        <?php endforeach; ?>
    </div>
</fieldset>
<p id="zw-poll-total-visibility-description" class="description zw-poll-edit-display__description"><?php echo esc_html(self::totalVisibilityDescription($total_min_votes)); ?></p>
        <?php
    }

    /**
     * Renders the poll closing deadline in the site timezone.
     *
     * @param WP_Post $post Poll post.
     */
    public function renderPlanning(WP_Post $post): void
    {
        $value = PollPostType::formatClosesAt(PollPostType::closesAt($post->ID), PollPostType::DEADLINE_INPUT_FORMAT);

        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
        ?>
<p class="zw-poll-edit-planning">
    <label for="zw-poll-closes-at"><?php esc_html_e('Einddatum', 'zw-poll'); ?></label>
    <input
        type="datetime-local"
        id="zw-poll-closes-at"
        name="zw_poll_closes_at"
        class="widefat"
        value="<?php echo esc_attr($value); ?>"
        data-now="<?php echo esc_attr((string) wp_date(PollPostType::DEADLINE_INPUT_FORMAT)); ?>"
    >
</p>
<p class="description">
    <?php esc_html_e('Datum en tijd gebruiken de tijdzone van deze site.', 'zw-poll'); ?>
</p>
<div class="notice notice-warning notice-alt inline zw-poll-edit-planning__warning" role="status" hidden>
    <p><?php esc_html_e('Deze datum is al verstreken. De poll sluit bij de eerstvolgende controle.', 'zw-poll'); ?></p>
</div>
        <?php
    }

    /**
     * Persists the classic form fields.
     *
     * @param positive-int $post_id Poll post ID.
     */
    public function save(int $post_id): void
    {
        // REST saves omit this form nonce and let registered meta callbacks validate input.
        $nonce = isset($_POST[self::NONCE_FIELD]) && is_string($_POST[self::NONCE_FIELD])
            ? sanitize_key(wp_unslash($_POST[self::NONCE_FIELD]))
            : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return;
        }
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        // Preserve options when another plugin removes the meta box.
        if (isset($_POST['zw_poll_options'])) {
            // update_post_meta() also applies PollPostType::sanitizeOptions().
            $raw_options = is_array($_POST['zw_poll_options'])
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rows sanitized field-by-field in readOptionRows().
                ? wp_unslash($_POST['zw_poll_options'])
                : [];
            update_post_meta($post_id, PollPostType::META_OPTIONS, self::readOptionRows($raw_options));
        }

        // Missing or invalid input preserves existing meta.
        if (isset($_POST['zw_poll_total_visibility']) && is_string($_POST['zw_poll_total_visibility'])) {
            $visibility = sanitize_key(wp_unslash($_POST['zw_poll_total_visibility']));
            if (in_array($visibility, PollPostType::totalVisibilityValues(), true)) {
                update_post_meta($post_id, PollPostType::META_TOTAL_VISIBILITY, $visibility);
            }
        }

        // Empty input clears the deadline; absent or invalid input preserves it.
        if (isset($_POST['zw_poll_closes_at']) && is_string($_POST['zw_poll_closes_at'])) {
            $raw_closes_at = sanitize_text_field(wp_unslash($_POST['zw_poll_closes_at']));
            if ($raw_closes_at === '') {
                delete_post_meta($post_id, PollPostType::META_CLOSES_AT);
            } elseif (($deadline = PollPostType::parseDeadline($raw_closes_at)) !== null) {
                update_post_meta($post_id, PollPostType::META_CLOSES_AT, $deadline);
            }
        }
    }

    /**
     * Returns labels for the total visibility radio group.
     *
     * @return array<string, string>
     */
    private static function totalVisibilityLabels(): array
    {
        return [
            PollPostType::TOTAL_VISIBILITY_DEFAULT => __('Site-instelling volgen', 'zw-poll'),
            PollPostType::TOTAL_VISIBILITY_HIDE => __('Altijd verbergen', 'zw-poll'),
            PollPostType::TOTAL_VISIBILITY_SHOW => __('Altijd tonen', 'zw-poll'),
        ];
    }

    /**
     * Describes the effective site-wide threshold.
     *
     * @param int $total_min_votes Configured minimum vote count.
     */
    private static function totalVisibilityDescription(int $total_min_votes): string
    {
        if ($total_min_votes === 0) {
            return __('Standaard wordt het aantal stemmen altijd getoond, omdat de drempel op 0 staat.', 'zw-poll');
        }

        return sprintf(
            /* translators: %s: configured minimum vote count. */
            _n(
                'Standaard wordt het aantal stemmen getoond zodra er %s stem is.',
                'Standaard wordt het aantal stemmen getoond zodra er %s of meer stemmen zijn.',
                $total_min_votes,
                'zw-poll'
            ),
            number_format_i18n($total_min_votes)
        );
    }

    /**
     * Reduces submitted option rows to sanitized option fields.
     *
     * @param array<int|string, mixed> $rows Submitted option rows.
     * @return array<int, array{id: string, label: string, imageId: int}>
     */
    private static function readOptionRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'id' => isset($row['id']) && is_string($row['id'])
                    ? sanitize_text_field($row['id'])
                    : '',
                'label' => isset($row['label']) && is_string($row['label'])
                    ? sanitize_text_field($row['label'])
                    : '',
                'imageId' => PollPostType::normalizeImageId($row['imageId'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Renders one option row.
     *
     * @param string                                         $index    Field index or the template placeholder.
     * @param array{id: string, label: string, imageId: int} $opt      Option row; id is empty for new rows.
     * @param int                                            $position One-based row number for the accessible name.
     */
    private function renderOptionRow(string $index, array $opt, int $position): void
    {
        /* translators: %d: answer number. */
        $option_name = sprintf(__('Antwoord %d', 'zw-poll'), $position);
        // Same <img> shape admin.js builds after picking, so both paths obey
        // the same stylesheet rule; core falls back to the full size when no
        // thumbnail exists.
        $thumbnail_url = $opt['imageId'] > 0 ? wp_get_attachment_image_url($opt['imageId'], 'thumbnail') : false;
        ?>
<li class="zw-poll-edit-option">
    <input type="hidden" name="zw_poll_options[<?php echo esc_attr($index); ?>][id]" value="<?php echo esc_attr($opt['id']); ?>">
    <input
        type="hidden"
        class="zw-poll-edit-option__image-id"
        name="zw_poll_options[<?php echo esc_attr($index); ?>][imageId]"
        value="<?php echo esc_attr((string) $opt['imageId']); ?>"
    >
    <input
        type="text"
        name="zw_poll_options[<?php echo esc_attr($index); ?>][label]"
        class="regular-text zw-poll-edit-option__label"
        maxlength="<?php echo esc_attr((string) PollPostType::MAX_OPTION_LEN); ?>"
        value="<?php echo esc_attr($opt['label']); ?>"
        aria-label="<?php echo esc_attr($option_name); ?>"
        placeholder="<?php echo esc_attr($option_name); ?>"
    >
    <?php
    $controls = [
        ['move-up', __('Omhoog', 'zw-poll'), '&uarr;', ''],
        ['move-down', __('Omlaag', 'zw-poll'), '&darr;', ''],
        ['remove', __('Antwoord verwijderen', 'zw-poll'), '&times;', ' button-link-delete'],
    ];
    foreach ($controls as [$action, $control_label, $icon, $extra_class]) {
        $button = sprintf(
            '<button type="button" class="button-link%1$s zw-poll-edit-option__%2$s" aria-label="%3$s">%4$s</button>',
            $extra_class,
            esc_attr($action),
            esc_attr($control_label),
            $icon
        );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes the tooltip and processes the controlled button markup.
        echo wp_get_tooltip($control_label, [
            'id' => sprintf('zw-poll-option-%s-%s-tooltip', $index, $action),
            'button' => $button,
        ]);
    }
    ?>
    <div class="zw-poll-edit-option__image">
        <?php // No whitespace inside the span: admin.css hides an :empty preview. ?>
        <span class="zw-poll-edit-option__preview"><?php if ($thumbnail_url) : ?><img class="zw-poll-edit-option__thumbnail" src="<?php echo esc_url($thumbnail_url); ?>" alt=""><?php endif; ?></span>
        <button type="button" class="button zw-poll-edit-option__choose-image">
            <?php esc_html_e('Afbeelding kiezen', 'zw-poll'); ?>
        </button>
        <button
            type="button"
            class="button-link-delete zw-poll-edit-option__remove-image"
            <?php if ($opt['imageId'] === 0) : ?>hidden<?php endif; ?>
        >
            <?php esc_html_e('Afbeelding verwijderen', 'zw-poll'); ?>
        </button>
    </div>
</li>
        <?php
    }
}
