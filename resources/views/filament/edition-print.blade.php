{{-- An edition of a report on paper. Whatever is written here reaches whoever gets the file: only what the edition says --}}
@php
    $text = \Modules\ActivityReport\Filament\Support\EditionSheet::text(...);
@endphp
<div>
    @if ($impersonation !== null)
        <p class="impersonation" role="status">{{ $impersonation }}</p>
    @endif

    <nav class="toolbar" aria-label="{{ $text('toolbar.label') }}">
        @foreach (['edition' => $editions, 'annex' => $annexes] as $choice => $options)
            <div class="choice" role="group" aria-labelledby="choice-{{ $choice }}">
                <p id="choice-{{ $choice }}">{{ $text('toolbar.'.$choice) }}</p>
                <div>
                    @foreach ($options as $option)
                        <a href="{{ $option['url'] }}" @if ($option['isCurrent']) aria-current="true" @endif>{{ $option['label'] }}</a>
                    @endforeach
                </div>
            </div>
        @endforeach
        <div class="actions">
            <a href="{{ $backUrl }}">{{ $text('toolbar.back') }}</a>
            <button type="button" onclick="window.print()">{{ $text('toolbar.print') }}</button>
        </div>
    </nav>

    <main class="stage">
        <article class="sheet">
            @if ($isDraft)
                <div class="draft-mark" aria-hidden="true">{{ $text('draft') }}</div>
            @endif

            <header>
                <p class="site">{{ $siteName }}</p>
                <h1>{{ $heading }}</h1>
                @if ($editionName !== null)
                    <p>{{ $editionName }}</p>
                @endif
                <p>{{ $period }}</p>
                @if ($until !== null)
                    <p>{{ $until }}</p>
                @endif
                @if ($isDraft)
                    <p><strong class="draft">{{ $text('draft') }}</strong></p>
                @endif
            </header>

            @foreach ($introduction as $paragraph)
                <p class="written">{{ $paragraph }}</p>
            @endforeach

            <section>
                <h2>{{ $text('summary.title') }}</h2>
                @if ($isEmpty)
                    <p>{{ $text('empty') }}</p>
                @else
                    <dl class="figures">
                        @foreach ($summary as $figure)
                            <div>
                                <dt>{{ $figure['label'] }}</dt>
                                <dd class="value">{{ $figure['value'] }}</dd>
                                @if ($figure['help'] !== null)
                                    <dd class="small">{{ $figure['help'] }}</dd>
                                @endif
                            </div>
                        @endforeach
                    </dl>
                @endif
                @if ($movement === null)
                    <dl class="lines">
                        <div>
                            <dt>{{ $members['title'] }}</dt>
                            <dd><strong>{{ $members['count'] }}</strong></dd>
                            @foreach ($members['ages'] as $age)
                                <dd>{{ $age }}</dd>
                            @endforeach
                        </div>
                    </dl>
                @endif
            </section>

            @if ($movement !== null)
                <section>
                    <h2>{{ $text('movement.title') }}</h2>
                    <dl class="figures">
                        @foreach ($movement['figures'] as $figure)
                            <div>
                                <dt>{{ $figure['label'] }}</dt>
                                <dd class="value">{{ $figure['value'] }}</dd>
                                @if ($figure['help'] !== null)
                                    <dd class="small">{{ $figure['help'] }}</dd>
                                @endif
                            </div>
                        @endforeach
                    </dl>
                    @if ($movement['why'] !== null)
                        <p class="why">{{ $movement['why'] }}</p>
                    @endif
                    @if ($members['ages'] !== [])
                        <dl class="lines">
                            <div>
                                <dt>{{ $text('movement.ages') }}</dt>
                                @foreach ($members['ages'] as $age)
                                    <dd>{{ $age }}</dd>
                                @endforeach
                            </div>
                        </dl>
                    @endif
                </section>
            @endif

            @foreach ($tables as $table)
                <section>
                    <h2>{{ $table['title'] }}</h2>
                    @include('activity-report::filament.partials.activities')
                </section>
            @endforeach

            @if ($campaigns !== [] || $sessions !== null)
                <section>
                    <h2>{{ $text('sections.campaigns') }}</h2>
                    @if ($campaigns !== [])
                        <table role="table">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th role="columnheader" scope="col">{{ $text('columns.campaign') }}</th>
                                    <th role="columnheader" scope="col" class="told">{{ $text('columns.sessions') }}</th>
                                    <th role="columnheader" scope="col" class="told wide">{{ $text('columns.players') }}</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup">
                                @foreach ($campaigns as $campaign)
                                    <tr role="row">
                                        <th role="rowheader" scope="row"><span class="title">{{ $campaign['title'] }}</span></th>
                                        <td role="cell" class="told" data-label="{{ $text('columns.sessions') }}">
                                            {{ $campaign['sessions'] }}
                                            @if ($campaign['sessionsHelp'] !== null)
                                                <span class="detail">{{ $campaign['sessionsHelp'] }}</span>
                                            @endif
                                        </td>
                                        <td role="cell" class="told" data-label="{{ $text('columns.players') }}">
                                            {{ $campaign['players'] }}{{ $campaign['isRegistered'] ? '*' : '' }}
                                            @if ($campaign['playersHelp'] !== null)
                                                <span class="detail">{{ $campaign['playersHelp'] }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                    @if ($sessions !== null)
                        <h3>{{ $sessions['title'] }}</h3>
                        @include('activity-report::filament.partials.activities', ['table' => $sessions])
                    @endif
                </section>
            @endif

            @if ($games !== [])
                <section>
                    <h2>{{ $text('sections.games') }}{{ $gamesAreRegistered ? '*' : '' }}</h2>
                    <dl class="figures">
                        @foreach ($games as $figure)
                            <div>
                                <dt>{{ $figure['label'] }}</dt>
                                <dd class="value">{{ $figure['value'] }}</dd>
                                @if ($figure['help'] !== null)
                                    <dd class="small">{{ $figure['help'] }}</dd>
                                @endif
                            </div>
                        @endforeach
                    </dl>
                    <dl class="lines">
                        @foreach ($gamesByPart as $part)
                            <div>
                                <dt>{{ $part['label'] }}</dt>
                                <dd>{{ $part['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </section>
            @endif

            @if ($internalLife !== null)
                <section>
                    <h2>{{ $text('internal_life.title') }}</h2>
                    @foreach ($internalLife['sources'] as $source)
                        <h3>{{ $source['title'] }}</h3>
                        @if ($source['figures'] !== [])
                            <dl class="figures">
                                @foreach ($source['figures'] as $figure)
                                    <div>
                                        <dt>{{ $figure['label'] }}</dt>
                                        <dd class="value">{{ $figure['value'] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        @endif
                        @if ($source['note'] !== null)
                            <p>{{ $source['note'] }}</p>
                        @endif
                    @endforeach
                    @if ($internalLife['note'] !== null)
                        <p>{{ $internalLife['note'] }}</p>
                    @endif
                </section>
            @endif

            @foreach ($sections as $section)
                <section>
                    <h2>{{ $section['title'] }}</h2>
                    @foreach ($section['paragraphs'] as $paragraph)
                        <p class="written">{{ $paragraph }}</p>
                    @endforeach
                </section>
            @endforeach

            @if ($annex !== null && $annex['rows'] !== [])
                <section class="annex">
                    <h2>{{ $annex['title'] }}</h2>
                    @if ($annex['help'] !== null)
                        <p class="help">{{ $annex['help'] }}</p>
                    @endif
                    @include('activity-report::filament.partials.activities', ['table' => $annex])
                </section>
            @endif

            @if ($notes !== [])
                <section class="notes">
                    <h2>{{ $text('notes.title') }}</h2>
                    @foreach ($notes as $note)
                        <p>{{ $note['mark'] ? '* ' : '' }}{{ $note['text'] }}</p>
                    @endforeach
                </section>
            @endif

            @if ($roles !== [])
                <section class="signatures" aria-label="{{ $text('signature.title') }}">
                    @if ($signedAt !== null)
                        <p>{{ $signedAt }}</p>
                    @endif
                    <div class="spaces">
                        @foreach ($roles as $role)
                            <div class="space">
                                <p>{{ $role }}</p>
                                <p class="line">{{ $text('signature.line') }}</p>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        </article>
    </main>
</div>
