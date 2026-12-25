{{-- Activities one by one: when, what, and how many people. The column of who it is not known of is there only for somebody --}}
<table role="table">
    <thead role="rowgroup">
        <tr role="row">
            <th role="columnheader" scope="col" class="when">{{ $text('columns.when') }}</th>
            <th role="columnheader" scope="col">{{ $text('columns.activity') }}</th>
            <th role="columnheader" scope="col" class="number wide">{{ $text('columns.attendees') }}</th>
            <th role="columnheader" scope="col" class="number">{{ $text('columns.members') }}</th>
            <th role="columnheader" scope="col" class="number">{{ $text('columns.non_members') }}</th>
            @if ($table['hasNoData'])
                <th role="columnheader" scope="col" class="number">{{ $text('columns.no_data') }}</th>
            @endif
            <th role="columnheader" scope="col" class="number wide">{{ $text('columns.volunteers') }}</th>
        </tr>
    </thead>
    <tbody role="rowgroup">
        @foreach ($table['rows'] as $row)
            <tr role="row">
                <td role="cell" class="when">{{ $row['when'][0] }}<span class="detail">{{ $row['when'][1] }}</span></td>
                <th role="rowheader" scope="row">
                    <span class="title">{{ $row['title'] }}</span>
                    @foreach ($row['details'] as $detail)
                        <span class="detail">{{ $detail }}</span>
                    @endforeach
                </th>
                @if ($row['isKnown'])
                    <td role="cell" class="number" data-label="{{ $text('columns.attendees') }}">{{ $row['attendees'] }}{{ $row['isRegistered'] ? '*' : '' }}</td>
                    <td role="cell" class="number" data-label="{{ $text('columns.members') }}">{{ $row['members'] }}</td>
                    <td role="cell" class="number" data-label="{{ $text('columns.non_members') }}">{{ $row['nonMembers'] }}</td>
                    @if ($table['hasNoData'])
                        <td role="cell" class="number" data-label="{{ $text('columns.no_data') }}">{{ $row['noData'] }}</td>
                    @endif
                @else
                    <td role="cell" class="number unknown" colspan="{{ $table['hasNoData'] ? 4 : 3 }}" data-label="{{ $text('columns.attendees') }}">{{ $row['attendees'] }}</td>
                @endif
                <td role="cell" class="number" data-label="{{ $text('columns.volunteers') }}">{{ $row['volunteers'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
