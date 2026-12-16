<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\User;
use App\Services\AttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Clock in/out are for the signed-in user only (no id in the URL); fix() and add() are behind staff.shifts. */
class AttendanceController extends Controller
{
    public function clockIn(Request $request): RedirectResponse
    {
        AttendanceService::clockIn($request->user());

        return $this->done('Clocked in');
    }

    public function clockOut(Request $request): RedirectResponse
    {
        AttendanceService::clockOut($request->user());

        return $this->done('Clocked out');
    }

    /** Times are Jakarta wall-clock ("2026-12-14 08:02") unless they carry an offset. */
    public function fix(Request $request, Attendance $attendance): RedirectResponse
    {
        $data = $request->validate(['clock_in_at' => ['required', 'date'], 'clock_out_at' => ['nullable', 'date']]);
        $parse = fn (?string $t) => $t ? CarbonImmutable::parse($t, 'Asia/Jakarta') : null;
        AttendanceService::fix($attendance, $parse($data['clock_in_at']), $parse($data['clock_out_at'] ?? null));

        return $this->done('Attendance updated');
    }

    /** A record nobody made (a forgotten clock-in), behind staff.shifts like fix(). */
    public function add(Request $request): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'], 'clock_in_at' => ['required', 'date'], 'clock_out_at' => ['nullable', 'date']]);
        $parse = fn (?string $t) => $t ? CarbonImmutable::parse($t, 'Asia/Jakarta') : null;
        AttendanceService::add(User::findOrFail($data['user_id']), $parse($data['clock_in_at']), $parse($data['clock_out_at'] ?? null));

        return $this->done('Attendance added');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
