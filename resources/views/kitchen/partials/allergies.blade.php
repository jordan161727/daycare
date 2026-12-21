{{-- Today's children with an allergy or medical alert, by room, severe first (QA E3). Read-only: it is the children's records (KitchenListController::allergies). --}}
    @forelse($rooms as $room => $rows)
        <section style="border: 1px solid #e7e9f0; border-radius: 14px; padding: 14px 16px;" class="bg-white dark:bg-slate-900 dark:!border-slate-700" data-kitchen-room="{{ $room }}">
            <h2 style="margin: 0 0 10px; font-size: 16px; font-weight: 700;">{{ $room }}</h2>
            <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
                <tbody>
                    @foreach($rows as $row)
                        @foreach($row['alerts'] as $alert)
                            <tr style="border-top: 1px solid #f0f1f5;">
                                <td style="padding: 8px 6px; width: 28%; font-weight: 600;">@if($loop->first){{ $row['child']->displayName() }}@endif</td>
                                <td style="padding: 8px 6px; width: 30%;">
                                    {{-- The same chip as every other screen (<x-child-alert>). --}}
                                    <x-child-alert :alert="$alert" style="white-space: normal;" />
                                </td>
                                <td style="padding: 8px 6px;" class="text-slate-600 dark:text-slate-300">
                                    {{-- Only what the record says; a blank is said, never filled in. --}}
                                    @if(filled($alert['reaction']))Reaction: {{ $alert['reaction'] }}.@else<span data-no-reaction>No reaction recorded.</span>@endif
                                    @if(filled($alert['action'])) Do: {{ $alert['action'] }}@endif
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </section>
    @empty
        <p style="font-size: 14px;" class="text-slate-500">No allergies or medical alerts for the children on today's roll.</p>
    @endforelse
