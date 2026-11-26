<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Single source of truth for knowledge-base intents.
 *
 * An intent is the hidden meaning of a user's question: what the person wants
 * to find out or do. Page cards declare which intents a page answers, the turn
 * planner declares the intent of the current question, and both sides must use
 * this exact list, order and wording — otherwise their embeddings drift apart
 * and the intent channel stops matching.
 *
 * Phrase rule: an intent phrase is written in English (the corpus language) as
 * "wants to <goal verb> <object> [<context>]", regardless of the language the
 * question was asked in. Both sides therefore live in the same embedding space.
 */
final class KbIntents
{
    public const IDENTIFY = 'identify';

    public const FIX = 'fix';

    public const PREVENT = 'prevent';

    public const LEARN = 'learn';

    public const CONFIGURE = 'configure';

    public const SCHEDULE = 'schedule';

    public const CHOOSE = 'choose';

    public const INSPECT = 'inspect';

    /**
     * Ordered catalog. The order is part of the contract: prompts must not sort it.
     *
     * @var array<string, array{label: string, definition: string, unknown: string, known: string}>
     */
    public const ALL = [
        self::IDENTIFY => [
            'label' => 'Identify a fault',
            'definition' => 'The user sees a symptom, an error code or unusual behaviour and wants to know what it is and what caused it. The name of the cause is unknown to them.',
            'unknown' => 'wants to understand why the pump stops after ten minutes of running',
            'known' => 'wants to understand what error E21 means on the controller',
        ],
        self::FIX => [
            'label' => 'Fix a known fault',
            'definition' => 'The user already knows what is broken and wants the repair: which part, what procedure, which torque or setting.',
            'unknown' => 'wants to stop the leak they can already see at the joint',
            'known' => 'wants to know how to replace the inlet valve seal',
        ],
        self::PREVENT => [
            'label' => 'Prevent a fault',
            'definition' => 'The user wants to avoid a problem before it appears: protection, environment, spare parts, service intervals.',
            'unknown' => 'wants to keep sand out of the pump intake',
            'known' => 'wants to know how to prevent frost damage to the controller',
        ],
        self::LEARN => [
            'label' => 'Understand a concept or process',
            'definition' => 'The user wants to know what something is or how it works, with no immediate action required.',
            'unknown' => 'wants to understand what dry running is and why it damages the pump',
            'known' => 'wants to know what a pressure switch does',
        ],
        self::CONFIGURE => [
            'label' => 'Configure or set up',
            'definition' => 'The user wants to change a setting, wire a device, or put new equipment into service.',
            'unknown' => 'wants to make the controller start and stop automatically',
            'known' => 'wants to set the start pressure on the pressure switch',
        ],
        self::SCHEDULE => [
            'label' => 'Plan timing',
            'definition' => 'The user wants to know when: service intervals, seasonal timing, how long a procedure takes.',
            'unknown' => 'wants to know how often the filters should be cleaned',
            'known' => 'wants to know the service interval for the gearbox oil',
        ],
        self::CHOOSE => [
            'label' => 'Choose equipment or a setting',
            'definition' => 'The user compares options and wants a recommendation for their situation.',
            'unknown' => 'wants to know which pump suits a shallow well',
            'known' => 'wants to know whether to use a 24 V or a 48 V controller',
        ],
        self::INSPECT => [
            'label' => 'Check or verify',
            'definition' => 'The user wants to test, measure or confirm the state of something before acting.',
            'unknown' => 'wants to check whether the pump is still working correctly',
            'known' => 'wants to know how to measure the insulation resistance of the motor',
        ],
    ];

    /** @return array<int, string> */
    public static function codes(): array
    {
        return array_keys(self::ALL);
    }

    public static function isValid(string $code): bool
    {
        return isset(self::ALL[$code]);
    }

    /**
     * The block both prompts embed, so the query phrase and the card phrase are
     * written under the same rules.
     */
    public static function promptBlock(): string
    {
        $lines = ['Allowed intent codes, in this exact order:'];

        foreach (self::ALL as $code => $intent) {
            $lines[] = "- {$code} ({$intent['label']}): {$intent['definition']}";
        }

        return implode("\n", $lines);
    }

    public static function plannerRules(): string
    {
        return implode("\n", [
            'Rules for intent_phrase:',
            '- English, one sentence, always starting with "wants to".',
            '- Describe the goal, not the wording of the question.',
            '- Use the variant that matches the knowledge state: when the cause is unknown to the user, describe the symptom; when the user named the thing, describe it by name.',
            '',
            'Rules for knowledge:',
            '- unknown — the user describes a symptom and never names the cause;',
            '- known — the user named the device, part, code or procedure.',
        ]);
    }
}
