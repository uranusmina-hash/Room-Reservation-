<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\Room;
use App\Services\ReservationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Admin only (see routes/web.php). */
class RoomController extends Controller
{
    public function __construct(private ReservationService $service)
    {
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:rooms,name'],
            'location' => ['nullable', 'string', 'max:255'],
        ], ['name.unique' => 'A room with that name already exists (it may be in the Archive).']);

        Room::create($data);

        return response()->json(['message' => 'Room added successfully.'], 201);
    }

    public function update(Request $request, Room $room)
    {
        abort_if($room->isArchived(), 422, 'Restore this room before editing it.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('rooms', 'name')->ignore($room->id)],
            'location' => ['nullable', 'string', 'max:255'],
        ], ['name.unique' => 'A room with that name already exists (it may be in the Archive).']);

        $room->update($data);

        return response()->json(['message' => 'Room updated successfully.']);
    }

    /**
     * "Delete" = ARCHIVE. The room is hidden and can no longer be booked, but
     * its reservation history is kept. Upcoming pending/approved reservations
     * are cancelled (their users are told); past ones are left untouched.
     */
    public function destroy(Room $room)
    {
        abort_if($room->isArchived(), 422, 'This room is already archived.');

        $cancelled = DB::transaction(function () use ($room) {
            $upcoming = Reservation::with('room')
                ->where('room_id', $room->id)
                ->whereIn('status', ['pending', 'approved'])
                ->whereDate('date', '>=', now()->toDateString())
                ->get()
                // Only those that have not ended yet.
                ->filter(fn (Reservation $r) => now()->lt(
                    $r->date->copy()->setTimeFromTimeString($r->endHm())
                ));

            foreach ($upcoming as $r) {
                $r->update([
                    'status' => 'cancelled',
                    'decided_at' => now(),
                    'reject_reason' => 'The room was archived by the administrator.',
                ]);

                $this->service->notify(
                    $r->user_id,
                    'cancelled',
                    'Your reservation for ' . $this->service->summary($r) . ' was cancelled because the room is no longer available.',
                    $r->id
                );
            }

            $room->forceFill(['archived_at' => now()])->save();

            return $upcoming->count();
        });

        return response()->json([
            'message' => $room->name . ' moved to the Archive.'
                . ($cancelled ? " $cancelled upcoming reservation" . ($cancelled === 1 ? '' : 's') . ' cancelled.' : ''),
        ]);
    }

    public function restore(Room $room)
    {
        abort_unless($room->isArchived(), 422, 'This room is not archived.');

        $room->forceFill(['archived_at' => null])->save();

        return response()->json(['message' => $room->name . ' restored.']);
    }

    /** Permanent delete. Archived rooms only. Removes the room's schedule AND reservation history. */
    public function forceDestroy(Room $room)
    {
        abort_unless($room->isArchived(), 422, 'Archive the room first, then delete it permanently.');

        $name = $room->name;
        $room->delete(); // schedules, reservations & slots go with it (cascade)

        return response()->json(['message' => $name . ' permanently deleted.']);
    }
}
