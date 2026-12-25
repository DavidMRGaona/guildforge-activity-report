<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Js;
use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextProblem;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditReportTexts;

/**
 * The texts of the board in a form: what is stored turned into its fields, and back. Plain text in all of
 * them. Which version is in front goes with it, so nobody writes over what they have not seen.
 */
final class TextsFields
{
    public const string REVISION = 'revision';

    public const string CLEAR_DAY = 'clearDay';

    /** The fields that are lists of items */
    public const array LISTS = ['sections', 'signature_roles'];

    /**
     * @return list<Component>
     */
    public static function all(): array
    {
        return [
            Hidden::make(self::REVISION),
            Section::make(self::text('introduction'))
                ->description(self::text('introduction_help'))
                ->schema([
                    // The section already says it: its label is only for a screen reader
                    Textarea::make('introduction')->label(self::text('introduction'))->hiddenLabel()->rows(8)->maxLength(BoardTexts::MAX_INTRODUCTION),
                ]),
            Section::make(self::text('sections'))
                ->description(self::text('sections_help'))
                ->schema([self::sections()]),
            Section::make(self::text('signature'))
                ->description(self::text('signature_help'))
                ->schema([
                    self::roles()->columnSpanFull(),
                    TextInput::make('signature_place')->label(self::text('signature_place'))->maxLength(Signature::MAX_PLACE),
                    DatePicker::make('signature_day')->label(self::text('signature_day'))->native(false)->displayFormat('d/m/Y')
                        // The picker only lets a day be taken away with a keyboard
                        ->live()
                        ->hintAction(Action::make(self::CLEAR_DAY)
                            ->label(self::text('signature_day_clear'))
                            ->visible(static fn (Get $get): bool => filled($get('signature_day')))
                            ->action(static function (DatePicker $component, EditReportTexts $livewire, Set $set): void {
                                $set('signature_day', null);
                                // The button goes, and with it the focus of whoever uses a keyboard
                                $livewire->js('document.getElementById('.Js::from($component->getId()).')?.focus()');
                            })),
                ])
                ->columns(2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fill(BoardTexts $texts): array
    {
        return [
            self::REVISION => $texts->revision,
            'introduction' => $texts->introduction,
            'sections' => array_map(static fn (TextSection $section): array => [
                'title' => $section->title,
                'body' => $section->body,
                'editions' => array_values(array_map(
                    static fn (Edition $edition): string => $edition->value,
                    array_filter(Edition::cases(), $section->isIn(...)),
                )),
            ], $texts->sections),
            'signature_roles' => $texts->signature->roles,
            'signature_place' => $texts->signature->place,
            'signature_day' => $texts->signature->day?->format('Y-m-d'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidTextsException
     */
    public static function read(array $data): BoardTexts
    {
        $sections = [];
        foreach (is_array($data['sections'] ?? null) ? $data['sections'] : [] as $section) {
            $section = is_array($section) ? $section : [];
            $editions = is_array($section['editions'] ?? null) ? $section['editions'] : [];
            $sections[] = [
                'title' => self::string($section['title'] ?? null),
                'body' => self::string($section['body'] ?? null),
                'inExternal' => in_array(Edition::External->value, $editions, true),
                'inMembers' => in_array(Edition::Members->value, $editions, true),
            ];
        }

        $day = DateTimeImmutable::createFromFormat('!Y-m-d', substr(self::string($data['signature_day'] ?? null), 0, 10));

        return new BoardTexts(
            self::string($data['introduction'] ?? null),
            BoardTexts::ofSections($sections),
            new Signature(
                array_values(array_map(self::string(...), is_array($data['signature_roles'] ?? null) ? $data['signature_roles'] : [])),
                self::string($data['signature_place'] ?? null),
                $day instanceof DateTimeImmutable ? $day : null,
            ),
        );
    }

    /**
     * The revision of the texts in front, as the form had it
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function revision(array $data): int
    {
        return is_numeric($data[self::REVISION] ?? null) ? (int) $data[self::REVISION] : -1;
    }

    /**
     * The path of the field a problem is about, in the state of the form
     *
     * @param  array<array-key, mixed>  $state
     */
    public static function about(InvalidTextsException $refused, array $state): string
    {
        $sections = array_keys(is_array($state['sections'] ?? null) ? $state['sections'] : []);

        return $refused->section === null ? $refused->field : 'sections.'.($sections[$refused->section] ?? $refused->section).'.'.$refused->field;
    }

    public static function problem(TextProblem $problem): string
    {
        return self::text('problems.'.$problem->value);
    }

    private static function sections(): Repeater
    {
        return Repeater::make('sections')
            ->label(self::text('sections'))
            ->hiddenLabel()
            ->schema([
                TextInput::make('title')
                    ->label(self::text('section_title'))
                    ->placeholder(self::text('section_title_example'))
                    ->required()
                    ->maxLength(TextSection::MAX_TITLE)
                    ->live(onBlur: true),
                Textarea::make('body')->label(self::text('section_body'))->required()->rows(8)->maxLength(TextSection::MAX_BODY),
                CheckboxList::make('editions')
                    ->label(self::text('section_editions'))
                    ->options([
                        Edition::External->value => DraftTexts::text('editions.external'),
                        Edition::Members->value => DraftTexts::text('editions.members'),
                    ])
                    ->default([Edition::External->value, Edition::Members->value])
                    ->required()
                    ->validationMessages(['required' => self::problem(TextProblem::NoEdition)])
                    ->columns(2),
            ])
            ->itemLabel(static fn (array $state): string => is_string($state['title'] ?? null) && $state['title'] !== '' ? $state['title'] : self::text('section_new'))
            ->addActionLabel(self::text('section_add'))
            ->defaultItems(0)
            ->maxItems(BoardTexts::MAX_SECTIONS)
            // Also without a mouse
            ->reorderableWithButtons()
            ->collapsible()
            ->deleteAction(static fn (Action $action): Action => $action
                ->requiresConfirmation()
                ->modalHeading(self::text('section_delete'))
                ->modalDescription(self::text('section_delete_help')));
    }

    private static function roles(): Repeater
    {
        return Repeater::make('signature_roles')
            ->label(self::text('signature_roles'))
            ->simple(
                TextInput::make('role')
                    ->label(self::text('signature_role'))
                    // A repeater of one field does not show its label, nor say it
                    ->extraInputAttributes(['aria-label' => self::text('signature_role')])
                    ->placeholder(self::text('signature_role_example'))
                    ->maxLength(Signature::MAX_ROLE),
            )
            ->addActionLabel(self::text('signature_role_add'))
            ->defaultItems(0)
            ->maxItems(Signature::MAX_ROLES)
            ->reorderableWithButtons();
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function text(string $key): string
    {
        return DraftTexts::text('texts.form.'.$key);
    }
}
