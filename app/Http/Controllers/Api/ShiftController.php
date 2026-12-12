<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ShiftController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $query = Shift::with('user');

        if (!$user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        if ($request->filled('bulan') && $request->filled('tahun')) {
            $query->whereMonth('tanggal', $request->bulan)
                  ->whereYear('tanggal', $request->tahun);
        }

        if ($request->filled('user_id') && $user->isAdmin()) {
            $query->where('user_id', $request->user_id);
        }

        $shifts = $query->orderBy('tanggal')->orderBy('jam_masuk')->orderBy('id')->get();

        // Untuk kompatibilitas APK Flutter (.firstOrNull), urutkan shift hari ini milik pegawai:
        // 1) Shift yang sedang aktif (sudah check-in, belum check-out)
        // 2) Shift yang belum check-in (paling awal jam_masuk-nya)
        // 3) Shift yang sudah selesai check-out
        $targetUserId = (!$user->isAdmin()) ? $user->id : ($request->filled('user_id') ? (int) $request->user_id : null);
        if ($targetUserId) {
            $today = Carbon::today()->toDateString();
            $todayAbsensis = Absensi::where('user_id', $targetUserId)
                ->whereDate('tanggal', $today)
                ->whereNotNull('shift_id')
                ->get()
                ->keyBy('shift_id');

            $shifts = $shifts->sortBy(function (Shift $s) use ($today, $todayAbsensis) {
                $tgl = $s->tanggal instanceof Carbon ? $s->tanggal->format('Y-m-d') : substr((string) $s->tanggal, 0, 10);
                $prio = 5;
                if ($tgl === $today) {
                    $abs = $todayAbsensis->get($s->id);
                    if ($abs && $abs->check_in && !$abs->check_out) {
                        $prio = 0; // Sedang aktif
                    } elseif (!$abs || !$abs->check_in) {
                        $prio = 1; // Berikutnya (belum absen masuk)
                    } else {
                        $prio = 2; // Sudah selesai
                    }
                }
                return sprintf('%s-%d-%s-%010d', $tgl, $prio, $s->jam_masuk ?? '00:00', $s->id);
            })->values();
        }

        return response()->json($shifts);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$user->canManageShift()) {
            return response()->json([
                'message' => 'Anda terdaftar sebagai pegawai absensi normal. Fitur input shift mandiri hanya untuk pegawai Shift dan unit IT/SIMRS.'
            ], 403);
        }

        $request->validate([
            'tanggal' => 'required|date',
            'jenis_shift' => 'required|in:pagi,siang,malam',
            'jam_masuk' => 'required|date_format:H:i',
            'jam_keluar' => 'required|date_format:H:i',
            'keterangan' => 'nullable|string',
        ]);

        // Izinkan hingga 2 shift berbeda dalam 1 hari (unik per user + tanggal + jenis_shift)
        $existingSame = Shift::where('user_id', $user->id)
            ->whereDate('tanggal', $request->tanggal)
            ->where('jenis_shift', $request->jenis_shift)
            ->first();

        if ($existingSame) {
            $existingSame->update([
                'jam_masuk' => $request->jam_masuk,
                'jam_keluar' => $request->jam_keluar,
                'keterangan' => $request->keterangan,
            ]);
            $shift = $existingSame;
        } else {
            $todayCount = Shift::where('user_id', $user->id)
                ->whereDate('tanggal', $request->tanggal)
                ->count();
            if ($todayCount >= 2) {
                return response()->json([
                    'message' => 'Maksimal 2 jadwal shift dalam 1 hari. Hapus salah satu shift terlebih dahulu jika ingin mengganti.'
                ], 422);
            }
            $shift = Shift::create([
                'user_id' => $user->id,
                'tanggal' => $request->tanggal,
                'jenis_shift' => $request->jenis_shift,
                'jam_masuk' => $request->jam_masuk,
                'jam_keluar' => $request->jam_keluar,
                'keterangan' => $request->keterangan,
            ]);
        }

        return response()->json(['message' => 'Shift berhasil disimpan', 'shift' => $shift], 201);
    }

    public function show(string $id)
    {
        $shift = Shift::with('user', 'absensi')->findOrFail($id);
        $this->authorizeAccess($shift);

        return response()->json($shift);
    }

    public function update(Request $request, string $id)
    {
        $shift = Shift::findOrFail($id);
        $this->authorizeAccess($shift);

        $request->validate([
            'tanggal' => 'sometimes|date',
            'jenis_shift' => 'sometimes|in:pagi,siang,malam',
            'jam_masuk' => 'sometimes|date_format:H:i',
            'jam_keluar' => 'sometimes|date_format:H:i',
            'keterangan' => 'nullable|string',
        ]);

        $targetTanggal = $request->input('tanggal', $shift->tanggal instanceof Carbon ? $shift->tanggal->toDateString() : (string) $shift->tanggal);
        $targetJenis = $request->input('jenis_shift', $shift->jenis_shift);

        $duplicate = Shift::where('user_id', $shift->user_id)
            ->where('id', '!=', $shift->id)
            ->whereDate('tanggal', $targetTanggal)
            ->where('jenis_shift', $targetJenis)
            ->exists();
        if ($duplicate) {
            return response()->json([
                'message' => 'Jadwal Shift ' . ucfirst($targetJenis) . ' pada tanggal tersebut sudah ada.',
            ], 422);
        }

        $otherCountOnDate = Shift::where('user_id', $shift->user_id)
            ->where('id', '!=', $shift->id)
            ->whereDate('tanggal', $targetTanggal)
            ->count();
        if ($otherCountOnDate >= 2) {
            return response()->json([
                'message' => 'Maksimal 2 jadwal shift dalam 1 hari pada tanggal tujuan.',
            ], 422);
        }

        $shift->update($request->only(['tanggal', 'jenis_shift', 'jam_masuk', 'jam_keluar', 'keterangan']));

        return response()->json(['message' => 'Shift berhasil diupdate', 'shift' => $shift]);
    }

    public function destroy(string $id)
    {
        $shift = Shift::findOrFail($id);
        $this->authorizeAccess($shift);

        $shift->delete();

        return response()->json(['message' => 'Shift berhasil dihapus']);
    }

    private function authorizeAccess(Shift $shift)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && $shift->user_id !== $user->id) {
            abort(403, 'Tidak diizinkan');
        }
    }
}
