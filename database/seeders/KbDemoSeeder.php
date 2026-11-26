<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Document;
use App\Models\DocumentPage;
use App\Models\PageCard;
use App\Support\KbIntents;
use Illuminate\Database\Seeder;

/**
 * A small synthetic corpus: a pump manual, a controller guide and a service
 * bulletin. It is written so that the channels disagree on purpose —
 * there are exact codes (E21, C-48, SP-40) that full text nails, paraphrases
 * that only vectors catch, and two pages that share the same topic but serve
 * different intents.
 */
class KbDemoSeeder extends Seeder
{
    public function run(): void
    {
        $documents = [
            [
                'name' => 'SP-40 Solar Pump — Installation and Operation Manual',
                'lang' => 'en',
                'country_id' => 1,
                'region_id' => 3,
                'pages' => [
                    [
                        'page' => 12,
                        'question' => 'What happens when the water level drops below the pump intake?',
                        'summary' => 'The controller detects a dry run, stops the motor and retries after a pause; repeated dry runs lock the pump out until it is reset.',
                        'body' => 'When the level falls below the intake the motor loses load, the current collapses and the controller stops the motor within two seconds. After a pause of ten minutes the controller retries. Three consecutive dry runs set the lockout.',
                        'intents' => [KbIntents::IDENTIFY, KbIntents::PREVENT],
                    ],
                    [
                        'page' => 18,
                        'question' => 'Where should the SP-40 be mounted relative to the water level?',
                        'summary' => 'Keep the intake at least one metre below the lowest seasonal water level and the controller above the flood line.',
                        'body' => 'The pump body must sit at least one metre below the lowest seasonal water level. The controller is IP65 but must stay above the flood line, in shade, with 10 cm of clearance for cooling.',
                        'intents' => [KbIntents::CONFIGURE, KbIntents::CHOOSE],
                    ],
                    [
                        'page' => 31,
                        'question' => 'What is the service interval for the SP-40?',
                        'summary' => 'Every 12 months or 2000 hours: inspect the seals, clean the intake screen and check the cable gland.',
                        'body' => 'Service the pump every 12 months or 2000 running hours, whichever comes first. In sandy water, clean the intake screen every month and replace the mechanical seal every two years.',
                        'intents' => [KbIntents::SCHEDULE, KbIntents::INSPECT],
                    ],
                ],
            ],
            [
                'name' => 'C-24 Controller — User Guide',
                'lang' => 'en',
                'country_id' => 1,
                'region_id' => 3,
                'pages' => [
                    [
                        'page' => 5,
                        'question' => 'What does error E21 mean on the C-24 controller?',
                        'summary' => 'E21 is a motor over-temperature fault: the heatsink exceeded 75 °C, the motor is stopped until it cools.',
                        'body' => 'E21 signals motor over-temperature. The heatsink sensor exceeded 75 °C. The controller derates output above 60 °C and stops at 75 °C. Check airflow, ambient temperature and the array voltage before restarting. E21 clears itself when the heatsink drops below 55 °C.',
                        'intents' => [KbIntents::IDENTIFY, KbIntents::FIX],
                    ],
                    [
                        'page' => 9,
                        'question' => 'How do I set the start pressure on the pressure switch?',
                        'summary' => 'Open the cover, turn the large nut clockwise to raise the cut-in pressure, then set the differential with the small nut.',
                        'body' => 'Isolate the circuit. Open the switch cover. The large nut sets the cut-in pressure, the small nut sets the differential. Turn clockwise to raise. Typical setting: cut-in 1.5 bar, differential 0.8 bar. Refit the cover and verify with a gauge.',
                        'intents' => [KbIntents::CONFIGURE],
                    ],
                    [
                        'page' => 14,
                        'question' => 'Which controller model is compatible with a 48 V array?',
                        'summary' => 'The C-24 accepts up to 30 V open circuit; a 48 V array needs the C-48 model with a 60 V input limit.',
                        'body' => 'The C-24 is rated for arrays up to 30 V open circuit, which suits 24 V nominal systems. A 48 V array requires the C-48, rated to 60 V. Do not connect a 48 V array to the C-24: the input capacitors fail above 34 V.',
                        'intents' => [KbIntents::CHOOSE, KbIntents::CONFIGURE],
                    ],
                ],
            ],
            [
                'name' => 'FSB-07 Field Service Bulletin — Dry Running and Overheating',
                'lang' => 'en',
                'country_id' => 2,
                'region_id' => 7,
                'pages' => [
                    [
                        'page' => 1,
                        'question' => 'Why does the motor cut out on a hot afternoon?',
                        'summary' => 'Two causes dominate: the heatsink derating above 40 °C ambient, and a dry intake at low water. Measure the ambient temperature and the intake level before replacing parts.',
                        'body' => 'Field returns show two dominating causes for a shutdown on a hot afternoon: ambient temperature above 40 °C, where the controller derates output, and a dry intake as the water level falls. Measure the ambient temperature at the controller, then the static water level. Only after both are ruled out suspect the motor.',
                        'intents' => [KbIntents::IDENTIFY, KbIntents::PREVENT],
                    ],
                    [
                        'page' => 4,
                        'question' => 'How do I check whether the pump is dry running?',
                        'summary' => 'Clamp the input current: a dry pump draws less than 30 % of its rated current and the flow stops within seconds.',
                        'body' => 'Clamp a meter around the DC input. A dry-running pump draws under 30 % of rated current while the motor keeps turning. Confirm with the flow meter: flow stops before the current collapses. Never test by running the pump dry for more than five seconds.',
                        'intents' => [KbIntents::INSPECT, KbIntents::IDENTIFY],
                    ],
                ],
            ],
        ];

        foreach ($documents as $documentData) {
            $document = Document::query()->updateOrCreate(
                ['name' => $documentData['name']],
                [
                    'lang' => $documentData['lang'],
                    'country_id' => $documentData['country_id'],
                    'region_id' => $documentData['region_id'],
                    'active' => true,
                ],
            );

            foreach ($documentData['pages'] as $pageData) {
                $page = DocumentPage::query()->updateOrCreate(
                    ['document_id' => $document->id, 'page' => $pageData['page']],
                    ['active' => true],
                );

                PageCard::query()->updateOrCreate(
                    ['document_page_id' => $page->id],
                    [
                        'question' => $pageData['question'],
                        'summary' => $pageData['summary'],
                        'body' => $pageData['body'],
                        'intents' => array_map(fn (string $code) => ['code' => $code], $pageData['intents']),
                        'status' => PageCard::STATUS_READY,
                        'include' => true,
                        'review_status' => 'approved',
                    ],
                );
            }
        }
    }
}
