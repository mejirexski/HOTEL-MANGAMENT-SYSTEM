<?php

namespace App\Livewire\FrontDesk;

use App\Enums\BookingStatus;
use App\Enums\RoomStatus;
use App\Models\Booking;
use App\Models\Room;
use App\Support\AuditLog;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class FrontDeskBoard extends Component
{
    private const ROLES = ['owner', 'general-manager', 'receptionist'];

    public string $tab = 'arrivals';
    public string $date = '';

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->date = now()->toDateString();
    }

    private function authorizeAccess(): void
    {
        abort_unless(Auth::user()->hasAnyRole(self::ROLES), 403);
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['arrivals', 'in-house', 'departures'], true)) {
            $this->tab = $tab;
        }
    }

    public function goToToday(): void
    {
        $this->date = now()->toDateString();
    }

    /** Interim shortcut until housekeeping (FR-09): a dirty or cleaning room is ready again. */
    public function markReady(int $roomId): void
    {
        $this->authorizeAccess();

        $room = Room::query()->find($roomId);

        if (! $room || ! in_array($room->status, [RoomStatus::Dirty, RoomStatus::Cleaning], true)) {
            return;
        }

        $before = $room->status->value;

        $room->update(['status' => RoomStatus::Available]);

        AuditLog::record('room.status_changed', $room, ['status' => $before], [
            'status' => RoomStatus::Available->value,
            'reason' => 'Marked ready from the front desk',
        ]);

        session()->flash('status', "Room {$room->room_number} is ready.");
    }

    private function selectedDate(string $today): string
    {
        $parts = explode('-', $this->date);

        if (count($parts) === 3 && ctype_digit(implode('', $parts)) && checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
            return sprintf('%04d-%02d-%02d', (int) $parts[0], (int) $parts[1], (int) $parts[2]);
        }

        return $today;
    }

    public function render()
    {
        $today = now()->toDateString();
        $date = $this->selectedDate($today);

        $relations = ['guest', 'room', 'roomType'];

        $arrivals = Booking::query()
            ->with($relations)
            ->blocking()
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Confirmed->value])
            ->where(function ($query) use ($date, $today) {
                $query->whereDate('check_in', $date);

                if ($date === $today) {
                    // Guests who should already have arrived and whose stay is still running.
                    $query->orWhere(fn ($late) => $late
                        ->whereDate('check_in', '<', $today)
                        ->whereDate('check_out', '>', $today));
                }
            })
            ->orderBy('check_in')
            ->orderBy('id')
            ->get();

        $inHouse = Booking::query()
            ->with($relations)
            ->where('status', BookingStatus::CheckedIn->value)
            ->orderBy('check_out')
            ->orderBy('id')
            ->get();

        $departures = Booking::query()
            ->with($relations)
            ->where('status', BookingStatus::CheckedIn->value)
            ->when(
                $date <= $today,
                fn ($q) => $q->whereDate('check_out', '<=', $date),
                fn ($q) => $q->whereDate('check_out', $date)
            )
            ->orderBy('check_out')
            ->orderBy('id')
            ->get();

        return view('livewire.front-desk.front-desk-board', [
            'today' => $today,
            'selectedDate' => $date,
            'arrivals' => $arrivals,
            'inHouse' => $inHouse,
            'departures' => $departures,
            'rows' => match ($this->tab) {
                'in-house' => $inHouse,
                'departures' => $departures,
                default => $arrivals,
            },
            'roomCounts' => Room::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'roomStatuses' => RoomStatus::cases(),
            'toClean' => Room::query()
                ->whereIn('status', [RoomStatus::Dirty->value, RoomStatus::Cleaning->value])
                ->orderByRaw('LENGTH(room_number), room_number')
                ->get(),
        ]);
    }
}