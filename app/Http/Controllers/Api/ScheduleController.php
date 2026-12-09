<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomSchedule;
use App\Services\ReservationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin only (see routes/web.php). Manages the CLASS blocks of each room:
 * add / edit / delete one block, or import many from a CSV.
 */
class ScheduleController extends Controller
{
    private const DAYS = [
        'mon' => 1, 'monday' => 1, 'tue' => 2, 'tues' => 2, 'tuesday' => 2,
        'wed' => 3, 'wednesday' => 3, 'thu' => 4, 'thur' => 4, 'thurs' => 4, 'thursday' => 4,
        'fri' => 5, 'friday' => 5, 'sat' => 6, 'saturday' => 6,
    ];

    public function store(Request $request)
    {
        $data = $this->validateBlock($request);
        $room = Room::active()->findOrFail($data['room_id']);

        if ($error = $this->problem($room->id, $data['day'], $data['start'], $data['end'])) {
            abort(422, $error);
        }

        RoomSchedule::create($this->row($room->id, $data));

        return response()->json(['message' => 'Class added to ' . $room->name . '.'], 201);
    }

    public function update(Request $request, RoomSchedule $schedule)
    {
        $data = $this->validateBlock($request, false);

        if ($error = $this->problem($schedule->room_id, $data['day'], $data['start'], $data['end'], $schedule->id)) {
            abort(422, $error);
        }

        $schedule->update($this->row($schedule->room_id, $data));

        return response()->json(['message' => 'Class updated.']);
    }

    public function destroy(RoomSchedule $schedule)
    {
        $schedule->delete();

        return response()->json(['message' => 'Class removed. That time is now free to reserve.']);
    }

    /**
     * CSV import. The browser parses the file and sends rows:
     * { room, day, start, end, course_section, instructor }.
     * ALL rows are checked first; if any row is wrong nothing is saved and
     * every problem is listed (with its CSV line number).
     * mode "append": add to the existing schedule; a row that overlaps a saved class is an error.
     * mode "replace": a row replaces ONLY the saved classes it overlaps (same room, same day).
     *                 Every other saved class is left untouched.
     */
    public function import(Request $request)
    {
        $payload = $request->validate([
            'mode' => ['required', 'in:append,replace'],
            'rows' => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*' => ['array'],
        ]);

        $rooms = Room::active()->get()->keyBy(fn ($r) => mb_strtolower(trim($r->name)));
        $replace = $payload['mode'] === 'replace';

        $errors = [];
        $parsed = [];

        foreach ($payload['rows'] as $i => $r) {
            $line = $i + 2; // row 1 of the file is the header

            $room = $rooms->get(mb_strtolower(trim((string) ($r['room'] ?? ''))));
            $day = $this->parseDay($r['day'] ?? '');
            $start = $this->parseTime($r['start'] ?? '');
            $end = $this->parseTime($r['end'] ?? '');

            if (! $room) {
                $errors[] = "Line $line: room \"" . ($r['room'] ?? '') . '" does not exist (or is archived).';
            } elseif ($day === null) {
                $errors[] = "Line $line: day \"" . ($r['day'] ?? '') . '" must be Monday to Saturday.';
            } elseif (! $start || ! $end) {
                $errors[] = "Line $line: start/end time is not valid (example: 07:00 or 7:00 AM).";
            } elseif ($msg = $this->timeProblem($start, $end)) {
                $errors[] = "Line $line: $msg";
            } else {
                $parsed[] = [
                    'line' => $line,
                    'room_id' => $room->id,
                    'day' => $day,
                    'start' => $start,
                    'end' => $end,
                    'course_section' => $this->clean($r['course_section'] ?? null),
                    'instructor' => $this->clean($r['instructor'] ?? null),
                ];
            }
        }

        // Overlaps inside the file itself.
        $seen = [];
        foreach ($parsed as $p) {
            foreach ($seen[$p['room_id'] . '-' . $p['day']] ?? [] as $o) {
                if ($p['start'] < $o['end'] && $p['end'] > $o['start']) {
                    $errors[] = "Line {$p['line']}: overlaps the class on line {$o['line']}.";
                    break;
                }
            }
            $seen[$p['room_id'] . '-' . $p['day']][] = $p;
        }

        // Overlaps with what is already saved (append mode only) and with reservations.
        if (! $errors) {
            foreach ($parsed as $p) {
                if (! $replace) {
                    $clash = RoomSchedule::where('room_id', $p['room_id'])
                        ->where('day_of_week', $p['day'])
                        ->where('start_time', '<', $p['end'] . ':00')
                        ->where('end_time', '>', $p['start'] . ':00')
                        ->exists();

                    if ($clash) {
                        $errors[] = "Line {$p['line']}: overlaps a class already saved for that room.";
                        continue;
                    }
                }

                if ($n = $this->reservationClashes($p['room_id'], $p['day'], $p['start'], $p['end'])) {
                    $errors[] = "Line {$p['line']}: $n upcoming reservation(s) already use that time. Cancel them first.";
                }
            }
        }

        if ($errors) {
            return response()->json([
                'message' => 'Nothing was imported. Please fix ' . count($errors) . ' problem' . (count($errors) === 1 ? '' : 's') . ' in the file.',
                'errors_list' => array_slice($errors, 0, 50),
            ], 422);
        }

        $replacedCount = 0;

        DB::transaction(function () use ($parsed, $replace, &$replacedCount) {
            foreach ($parsed as $p) {
                if ($replace) {
                    // Remove only the saved classes that this row overlaps.
                    $replacedCount += RoomSchedule::where('room_id', $p['room_id'])
                        ->where('day_of_week', $p['day'])
                        ->where('start_time', '<', $p['end'] . ':00')
                        ->where('end_time', '>', $p['start'] . ':00')
                        ->delete();
                }

                RoomSchedule::create($this->row($p['room_id'], $p));
            }
        });

        return response()->json([
            'message' => count($parsed) . ' class' . (count($parsed) === 1 ? '' : 'es') . ' imported'
                . ($replace ? ($replacedCount ? " ($replacedCount overlapping class" . ($replacedCount === 1 ? '' : 'es') . ' replaced).' : ' (no existing class was overlapped).') : '.'),
        ]);
    }

    // ------------------------------------------------------------------

    private function validateBlock(Request $request, bool $withRoom = true): array
    {
        $rules = [
            'day' => ['required', 'integer', 'between:1,6'],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i'],
            'course_section' => ['nullable', 'string', 'max:255'],
            'instructor' => ['nullable', 'string', 'max:255'],
        ];

        if ($withRoom) {
            $rules['room_id'] = ['required', 'integer', 'exists:rooms,id'];
        }

        return $request->validate($rules, ['day.between' => 'Pick Monday to Saturday (Sunday has no schedule).']);
    }

    private function row(int $roomId, array $d): array
    {
        return [
            'room_id' => $roomId,
            'day_of_week' => (int) $d['day'],
            'start_time' => $d['start'] . ':00',
            'end_time' => $d['end'] . ':00',
            'course_section' => $this->clean($d['course_section'] ?? null),
            'instructor' => $this->clean($d['instructor'] ?? null),
        ];
    }

    private function clean(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, 255);
    }

    private function timeProblem(string $start, string $end): ?string
    {
        if ($start >= $end) {
            return 'End time must be after start time.';
        }

        if (ReservationService::toMinutes($start) % 30 || ReservationService::toMinutes($end) % 30) {
            return 'Times must be on the 30-minute schedule (:00 or :30).';
        }

        if ($start < ReservationService::OPEN || $end > ReservationService::CLOSE) {
            return 'Classes must be between 7:00 AM and 9:00 PM.';
        }

        return null;
    }

    /** Error message for a single block, or null when it can be saved. */
    private function problem(int $roomId, int $day, string $start, string $end, ?int $ignoreId = null): ?string
    {
        if ($msg = $this->timeProblem($start, $end)) {
            return $msg;
        }

        $clash = RoomSchedule::where('room_id', $roomId)
            ->where('day_of_week', $day)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('start_time', '<', $end . ':00')
            ->where('end_time', '>', $start . ':00')
            ->exists();

        if ($clash) {
            return 'That time overlaps another class in this room on the same day.';
        }

        if ($n = $this->reservationClashes($roomId, $day, $start, $end)) {
            return "$n upcoming reservation(s) already use that time. Cancel them first, then add the class.";
        }

        return null;
    }

    /** Upcoming pending/approved reservations that a class on this weekday/time would collide with. */
    private function reservationClashes(int $roomId, int $day, string $start, string $end): int
    {
        return Reservation::where('room_id', $roomId)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('date', '>=', now()->toDateString())
            ->where('start_time', '<', $end . ':00')
            ->where('end_time', '>', $start . ':00')
            ->get(['date'])
            ->filter(fn ($r) => $r->date->dayOfWeek === $day)
            ->count();
    }

    private function parseDay(mixed $v): ?int
    {
        $v = mb_strtolower(trim((string) $v));

        if (preg_match('/^[1-6]$/', $v)) {
            return (int) $v;
        }

        return self::DAYS[$v] ?? null;
    }

    /** "7:00", "07:00", "7:00 AM", "1:30 pm" -> "HH:MM", or null. */
    private function parseTime(mixed $v): ?string
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?\s*([ap]m)?$/i', trim((string) $v), $m)) {
            return null;
        }

        [$h, $min] = [(int) $m[1], (int) $m[2]];

        if (! empty($m[3])) {
            if ($h < 1 || $h > 12) {
                return null;
            }
            $h = ($h % 12) + (strtolower($m[3]) === 'pm' ? 12 : 0);
        }

        return $h > 23 || $min > 59 ? null : sprintf('%02d:%02d', $h, $min);
    }
}
