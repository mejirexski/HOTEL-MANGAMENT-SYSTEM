<div class="py-8">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">

        @if (session('status'))
            <div class="rounded-md bg-green-50 p-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif

        <div class="flex flex-col gap-3 px-4 sm:flex-row sm:items-end sm:justify-between sm:px-0">
            <div class="flex items-end gap-2">
                <div>
                    <label class="block text-xs font-medium uppercase text-gray-500">Date</label>
                    <input type="date" wire:model.live="date" class="mt-1 rounded-md border-gray-300 text-sm shadow-sm">
                </div>
                @if ($selectedDate !== $today)
                    <button type="button" wire:click="goToToday"
                            class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Today</button>
                @endif
            </div>

            <a href="{{ route('bookings.create', ['walkin' => 1]) }}"
               class="rounded-md bg-gray-800 px-4 py-2 text-center text-sm font-semibold text-white hover:bg-gray-700">
                Walk-in
            </a>
        </div>

        {{-- Room status counts --}}
        <div class="flex flex-wrap gap-2 px-4 sm:px-0">
            @foreach ($roomStatuses as $s)
                <span class="rounded-full px-3 py-1 text-xs {{ $s->badgeClasses() }}">
                    {{ $s->label() }}: {{ $roomCounts[$s->value] ?? 0 }}
                </span>
            @endforeach
        </div>

        {{-- Rooms waiting to be cleaned --}}
        @if ($toClean->isNotEmpty())
            <div class="bg-white p-4 shadow sm:rounded-lg">
                <h3 class="mb-2 text-sm font-semibold text-gray-800">Rooms to clean</h3>
                <p class="mb-3 text-xs text-gray-500">Housekeeping tasks arrive with FR-09. Until then, mark a room ready here once it has been cleaned.</p>

                <div class="flex flex-wrap gap-2">
                    @foreach ($toClean as $r)
                        <span class="inline-flex items-center gap-2 rounded-md border border-gray-200 px-2 py-1 text-sm" wire:key="clean-{{ $r->id }}">
                            Room {{ $r->room_number }}
                            <span class="rounded-full px-2 py-0.5 text-xs {{ $r->status->badgeClasses() }}">{{ $r->status->label() }}</span>
                            <button type="button" wire:click="markReady({{ $r->id }})" class="text-indigo-600 hover:underline">Mark ready</button>
                        </span>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Tabs --}}
        <div class="flex gap-1 border-b border-gray-200 px-4 sm:px-0">
            @foreach ([['arrivals', 'Arrivals', $arrivals->count()], ['in-house', 'In-house', $inHouse->count()], ['departures', 'Departures', $departures->count()]] as [$key, $label, $count])
                <button type="button" wire:click="setTab('{{ $key }}')"
                        class="-mb-px border-b-2 px-4 py-2 text-sm font-medium {{ $tab === $key ? 'border-indigo-500 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700' }}">
                    {{ $label }} <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">{{ $count }}</span>
                </button>
            @endforeach
        </div>

        <div class="overflow-x-auto bg-white shadow sm:rounded-lg">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Reference</th>
                        <th class="px-4 py-3">Guest</th>
                        <th class="px-4 py-3">Room</th>
                        <th class="px-4 py-3">Stay</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($rows as $b)
                        <tr wire:key="{{ $tab }}-{{ $b->id }}">
                            <td class="whitespace-nowrap px-4 py-3 font-mono text-xs font-semibold">
                                <a href="{{ route('bookings.show', $b) }}" class="text-indigo-600 hover:underline">{{ $b->reference }}</a>
                            </td>
                            <td class="px-4 py-3">
                                <p class="font-medium text-gray-900">{{ $b->guest?->full_name }}</p>
                                <p class="text-xs text-gray-500">{{ $b->guest?->phone }}</p>
                            </td>
                            <td class="px-4 py-3">
                                {{ $b->room?->room_number }}
                                <p class="text-xs text-gray-500">{{ $b->roomType?->name }}</p>
                                @if ($b->room)
                                    <span class="rounded-full px-2 py-0.5 text-xs {{ $b->room->status->badgeClasses() }}">{{ $b->room->status->label() }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                {{ $b->check_in->format('d M') }} to {{ $b->check_out->format('d M Y') }}
                                <p class="text-xs text-gray-500">{{ $b->nights() }} {{ \Illuminate\Support\Str::plural('night', $b->nights()) }}, {{ $b->adults }} adults, {{ $b->children }} children</p>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded-full px-2 py-0.5 text-xs {{ $b->status->badgeClasses() }}">{{ $b->status->label() }}</span>
                                @if ($tab === 'arrivals' && $b->check_in->toDateString() < $today)
                                    <p class="text-xs font-semibold text-red-600">Late arrival</p>
                                @endif
                                @if ($tab === 'departures' && $b->check_out->toDateString() < $today)
                                    <p class="text-xs font-semibold text-red-600">Overdue departure</p>
                                @endif
                            </td>
                            <td class="space-x-3 whitespace-nowrap px-4 py-3 text-right">
                                @if ($tab === 'arrivals')
                                    <a href="{{ route('bookings.show', [$b, 'open' => 'checkin']) }}" class="font-semibold text-green-700 hover:underline">Check in</a>
                                @elseif ($tab === 'in-house')
                                    <a href="{{ route('bookings.show', [$b, 'open' => 'move']) }}" class="text-indigo-600 hover:underline">Move room</a>
                                    <a href="{{ route('bookings.show', [$b, 'open' => 'checkout']) }}" class="font-semibold text-gray-800 hover:underline">Check out</a>
                                @else
                                    <a href="{{ route('bookings.show', [$b, 'open' => 'checkout']) }}" class="font-semibold text-gray-800 hover:underline">Check out</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-6 text-center text-gray-500">Nothing here.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>