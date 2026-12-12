<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ShiftController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $bulan = $request->get('bulan', Carbon::now()->month);
        $tahun = $request->get('tahun', Carbon::now()->year);

        $query = Shift::with('user')->whereMonth('tanggal', $bulan)->whereYear('tanggal', $tahun);
        if (!$user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        $shifts = $query->orderBy('tanggal')->orderBy('jam_masuk')->orderBy('id')->get();
        $users = $user->isAdmin()
            ? User::whereIn('role', ['pegawai', 'kepala_unit', 'admin'])
                ->where(function ($q) {
                    $q->where('jenis_absensi', 'shift')
                      ->orWhereIn('unit', ['IT', 'SIMRS', 'Instalasi SIMRS', 'Instalasi IT', 'SIRS', 'TI'])
                      ->orWhere('unit', 'like', '%SIMRS%')
                      ->orWhere('unit', 'like', '%IT%');
                })
                ->orderBy('name')
                ->get()
            : [];

        return view('shift.index', compact('shifts', 'bulan', 'tahun', 'users'));
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$user->canManageShift()) {
            return back()->with('error', 'Anda terdaftar sebagai pegawai absensi normal. Fitur input shift mandiri hanya untuk pegawai Shift dan unit IT/SIMRS.');
        }

        $isAdmin = $user->isAdmin();

        $request->validate([
            'user_ids' => $isAdmin ? 'required|array' : 'nullable',
            'user_ids.*' => 'exists:users,id',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date|after_or_equal:tanggal_mulai',
            'jenis_shift' => 'required|in:pagi,siang,malam',
            'jam_masuk' => 'required|date_format:H:i',
            'jam_keluar' => 'required|date_format:H:i',
            'keterangan' => 'nullable|string',
        ]);

        $userIds = $isAdmin ? $request->user_ids : [auth()->id()];
        $period = \Carbon\CarbonPeriod::create($request->tanggal_mulai, $request->tanggal_selesai);

        $liburDates = \App\Models\Libur::whereBetween('tanggal', [$request->tanggal_mulai, $request->tanggal_selesai])
            ->pluck('tanggal')
            ->map(fn($d) => $d->format('Y-m-d'))
            ->toArray();

        $count = 0;
        $skippedMax = 0;
        foreach ($userIds as $userId) {
            foreach ($period as $date) {
                $tanggal = $date->format('Y-m-d');

                if ($request->has('skip_sabtu') && $date->isSaturday()) continue;
                if ($request->has('skip_minggu') && $date->isSunday()) continue;
                if ($request->has('skip_libur') && in_array($tanggal, $liburDates)) continue;

                $jamMasuk = $request->jam_masuk;
                $jamKeluar = $request->jam_keluar;

                if ($date->isFriday() && $request->jenis_shift == 'pagi' && $jamKeluar == '16:00') {
                    $jamKeluar = '17:00';
                }

                $existingSame = Shift::where('user_id', $userId)
                    ->whereDate('tanggal', $tanggal)
                    ->where('jenis_shift', $request->jenis_shift)
                    ->first();

                if ($existingSame) {
                    $existingSame->update([
                        'jam_masuk' => $jamMasuk,
                        'jam_keluar' => $jamKeluar,
                        'keterangan' => $request->keterangan,
                    ]);
                    $count++;
                } else {
                    $dayCount = Shift::where('user_id', $userId)->whereDate('tanggal', $tanggal)->count();
                    if ($dayCount >= 2) {
                        $skippedMax++;
                        continue; // Maksimal 2 shift per hari
                    }
                    Shift::create([
                        'user_id' => $userId,
                        'tanggal' => $tanggal,
                        'jenis_shift' => $request->jenis_shift,
                        'jam_masuk' => $jamMasuk,
                        'jam_keluar' => $jamKeluar,
                        'keterangan' => $request->keterangan,
                    ]);
                    $count++;
                }
            }
        }

        if ($count === 0) {
            $msg = $skippedMax > 0
                ? "Tidak ada jadwal shift yang disimpan karena tanggal tersebut sudah memiliki maksimal 2 shift/hari ($skippedMax dilewati)."
                : 'Tidak ada jadwal shift yang disimpan pada rentang tanggal tersebut.';
            return back()->with('info', $msg);
        }

        $firstDate = Carbon::parse($request->tanggal_mulai);
        $successMsg = "$count jadwal shift berhasil disimpan." . ($skippedMax > 0 ? " ($skippedMax dilewati karena sudah mencapai maks 2 shift/hari)" : '');
        return redirect()->route('shift.index', [
            'bulan' => $firstDate->month,
            'tahun' => $firstDate->year,
        ])->with('success', $successMsg);
    }

    public function destroy(Shift $shift)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && $shift->user_id !== $user->id) {
            abort(403);
        }
        $shift->delete();
        return back()->with('success', 'Shift berhasil dihapus.');
    }

    public function bulkDestroy(Request $request)
    {
        $request->validate([
            'shift_ids' => 'required|array|min:1',
            'shift_ids.*' => 'integer|exists:shifts,id',
        ]);

        $user = auth()->user();
        $query = Shift::whereIn('id', $request->shift_ids);
        if (!$user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        $deleted = $query->delete();
        return back()->with('success', "$deleted jadwal shift berhasil dihapus.");
    }
}
