<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\Libur;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AbsensiController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $bulan = $request->get('bulan', Carbon::now()->month);
        $tahun = $request->get('tahun', Carbon::now()->year);

        $query = Absensi::with(['user', 'shift'])->whereMonth('tanggal', $bulan)->whereYear('tanggal', $tahun);

        if (!$user->isAdmin()) {
            $query->where('user_id', $user->id);
        } elseif ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        $absensis       = $query->orderBy('tanggal', 'desc')->orderBy('id', 'desc')->paginate(20);
        $todayAbsensis  = Absensi::with('shift')->where('user_id', $user->id)->whereDate('tanggal', Carbon::today())->orderBy('id')->get();
        $todayShifts    = Shift::where('user_id', $user->id)->whereDate('tanggal', Carbon::today())->orderBy('jam_masuk')->orderBy('id')->get();
        $openToday      = $todayAbsensis->first(fn(Absensi $a) => $a->check_in && !$a->check_out);
        $usedShiftIds   = $todayAbsensis->filter(fn(Absensi $a) => $a->check_in)->pluck('shift_id')->filter()->values()->all();
        $availableShifts = $todayShifts->reject(fn(Shift $s) => in_array($s->id, $usedShiftIds, true))->values();
        $nextShiftToday = $availableShifts->first();

        if ($openToday) {
            $absensiHariIni = $openToday;
            $shiftHariIni   = $openToday->shift ?? $nextShiftToday;
        } elseif ($nextShiftToday && $todayAbsensis->filter(fn(Absensi $a) => $a->check_in)->count() < 2) {
            // Shift 1 sudah selesai dan ada Shift 2 menunggu -> siapkan form untuk Check-In Shift 2
            $absensiHariIni = null;
            $shiftHariIni   = $nextShiftToday;
        } else {
            $absensiHariIni = $todayAbsensis->last();
            $shiftHariIni   = $absensiHariIni?->shift ?? $todayShifts->first();
        }
        if ((!$absensiHariIni || !$absensiHariIni->check_in) && Carbon::now()->hour < 14) {
            $absensiKemarin = Absensi::with('shift')
                ->where('user_id', $user->id)
                ->whereDate('tanggal', Carbon::yesterday())
                ->whereNotNull('check_in')
                ->whereNull('check_out')
                ->first();
            if ($absensiKemarin && $absensiKemarin->shift) {
                $s = $absensiKemarin->shift;
                $isOvernight = $s->jenis_shift === 'malam'
                    || $s->jam_keluar <= $s->jam_masuk
                    || ($user->isItUnit() && (
                        $s->jenis_shift === 'oncall'
                        || str_contains(strtolower((string) $s->keterangan), 'on-call')
                        || str_contains(strtolower((string) $s->keterangan), 'on call')
                    ));
                if ($isOvernight) {
                    $absensiHariIni = $absensiKemarin;
                    $shiftHariIni = $s;
                }
            }
        }
        $liburHariIni   = Libur::whereDate('tanggal', Carbon::today())->first();

        return view('absensi.index', compact(
            'absensis', 'bulan', 'tahun', 'shiftHariIni', 'absensiHariIni',
            'liburHariIni', 'todayAbsensis', 'todayShifts', 'availableShifts'
        ));
    }

    public function checkIn(Request $request)
    {
        if (!config('attendance.web_enabled', false)) {
            return $this->webError($request, 'Absensi melalui Web dinonaktifkan. Silakan gunakan aplikasi Android RSUD.');
        }

        if ($ipError = $this->checkAllowedWebIp($request)) {
            return $ipError;
        }

        $cameraEnabled = (bool) config('attendance.web_camera_enabled', true);

        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0',
            'shift_id' => 'nullable|exists:shifts,id',
            'foto' => ($cameraEnabled ? 'required' : 'nullable') . '|image|max:3072',
        ]);

        $user = auth()->user();
        $today = Carbon::today()->toDateString();

        $todayAbsensis = Absensi::where('user_id', $user->id)->whereDate('tanggal', $today)->orderBy('id', 'desc')->get();
        if ($todayAbsensis->contains(fn(Absensi $a) => $a->check_in && !$a->check_out)) {
            return back()->with('error', 'Anda masih memiliki shift aktif yang belum check-out. Silakan check-out terlebih dahulu.');
        }
        $completedToday = $todayAbsensis->filter(fn(Absensi $a) => $a->check_in !== null);
        if ($completedToday->count() >= 2) {
            return back()->with('error', 'Anda sudah menyelesaikan maksimal 2 shift absensi hari ini.');
        }
        $usedShiftIds = $completedToday->pluck('shift_id')->filter()->values()->all();

        // Cek jadwal shift hari ini yang belum dipakai absen
        $shift = null;
        if ($request->filled('shift_id')) {
            $candidate = Shift::where('id', $request->shift_id)
                ->where('user_id', $user->id)
                ->whereDate('tanggal', $today)
                ->first();
            if (!$candidate) {
                return back()->with('error', 'Jadwal shift yang dipilih tidak ditemukan untuk hari ini.');
            }
            if (in_array($candidate->id, $usedShiftIds, true)) {
                return back()->with('error', 'Shift ' . ucfirst($candidate->jenis_shift) . ' hari ini sudah digunakan untuk absen.');
            }
            $shift = $candidate;
        }
        if (!$shift) {
            $shift = Shift::where('user_id', $user->id)
                ->whereDate('tanggal', $today)
                ->when(!empty($usedShiftIds), fn($q) => $q->whereNotIn('id', $usedShiftIds))
                ->orderBy('jam_masuk')
                ->orderBy('id')
                ->first();
        }

        // Dukungan Check-In Shift Malam lintas hari lewat tengah malam (00:00 - 11:59)
        $absensiDate = $today;
        if (!$shift && $completedToday->isEmpty() && Carbon::now()->hour < 12) {
            $yesterday = Carbon::yesterday()->toDateString();
            $usedYesterdayIds = Absensi::where('user_id', $user->id)
                ->whereDate('tanggal', $yesterday)
                ->whereNotNull('check_in')
                ->pluck('shift_id')
                ->filter()
                ->values()
                ->all();

            $yesterdayNight = Shift::where('user_id', $user->id)
                ->whereDate('tanggal', $yesterday)
                ->when(!empty($usedYesterdayIds), fn($q) => $q->whereNotIn('id', $usedYesterdayIds))
                ->orderBy('id', 'desc')
                ->get()
                ->first(function (Shift $s) use ($yesterday) {
                    $isOvernight = $s->jenis_shift === 'malam' || $s->jam_keluar <= $s->jam_masuk;
                    if (!$isOvernight) {
                        return false;
                    }
                    $jamKeluar = Carbon::parse($yesterday . ' ' . $s->jam_keluar)->addDay();
                    return Carbon::now()->lte($jamKeluar);
                });

            if ($yesterdayNight) {
                $shift = $yesterdayNight;
                $absensiDate = $yesterday;
            }
        }
        if ($completedToday->isNotEmpty() && !$shift) {
            return back()->with('error', 'Anda sudah melakukan check-in hari ini. Untuk absen shift ke-2, tambahkan jadwal shift kedua terlebih dahulu.');
        }
        $isOnCall = $user->isItUnit() && $shift && (
            $shift->jenis_shift === 'oncall'
            || str_contains(strtolower((string) $shift->keterangan), 'on call')
            || str_contains(strtolower((string) $shift->keterangan), 'on-call')
        );

        if (!$isOnCall) {
            if ($request->filled('accuracy') && (float) $request->accuracy > 100) {
                return $this->webError($request, 'Akurasi GPS terlalu rendah (' . round((float) $request->accuracy) . ' meter). Pindah ke area lebih terbuka dan coba lagi.');
            }
            $jarak = $this->hitungJarak($request->latitude, $request->longitude, config("attendance.latitude"), config("attendance.longitude"));
            if ($jarak > config("attendance.radius")) {
                return $this->webError($request, 'Anda berada di luar area absen. Jarak: ' . round($jarak) . ' meter.');
            }
        }

        $fotoPath = $request->hasFile('foto')
            ? $request->file('foto')->store('foto-absensi', 'public')
            : null;

        if ($user->jenis_absensi === 'shift' && !$user->isHybrid() && !$shift) {
            return back()->with('error', 'Anda belum memiliki jadwal shift hari ini. Silakan tambahkan jadwal shift terlebih dahulu.');
        }

        if (!$shift) {
            $hariIni = Carbon::today()->dayOfWeek;
            if (in_array($hariIni, config('attendance.hari_libur'))) {
                $msg = $user->isItUnit()
                    ? 'Hari ini akhir pekan (Sabtu/Minggu). Jika Anda bertugas On-Call / Shift IT, silakan input jadwal Shift terlebih dahulu di menu Jadwal Shift.'
                    : 'Hari ini adalah hari libur. Absensi tidak tersedia.';
                return back()->with('error', $msg);
            }
            $liburNasional = Libur::whereDate('tanggal', Carbon::today())->first();
            if ($liburNasional) {
                $msg = $user->isItUnit()
                    ? 'Hari ini libur nasional (' . $liburNasional->nama_libur . '). Jika Anda bertugas On-Call IT, silakan input jadwal Shift terlebih dahulu.'
                    : 'Hari ini adalah hari libur nasional: ' . $liburNasional->nama_libur . '. Absensi tidak tersedia.';
                return back()->with('error', $msg);
            }
        }

        $status = 'hadir';
        $toleransiShift = (int) config('attendance.toleransi_menit', 30);
        $toleransiNormal = (int) config('attendance.toleransi_normal_menit', 30);

        if ($shift) {
            if (!$shift->isOnCall()) {
                $jamMasuk = Carbon::parse($absensiDate . ' ' . $shift->jam_masuk);
                if (Carbon::now()->gt($jamMasuk->addMinutes($toleransiShift))) {
                    $status = 'terlambat';
                }
            }
        } else {
            $hariIni   = Carbon::today()->dayOfWeek;
            $jamKantor = config('attendance.jam_kantor')[$hariIni] ?? ['masuk' => '07:30'];
            $jamMasuk  = Carbon::parse($today . ' ' . $jamKantor['masuk']);
            if (Carbon::now()->gt($jamMasuk->addMinutes($toleransiNormal))) {
                $status = 'terlambat';
            }
        }

        $draftRow = $absensiDate === $today
            ? $todayAbsensis->first(fn(Absensi $a) => !$a->check_in && ($a->shift_id === $shift?->id || $a->shift_id === null))
            : null;
        if ($draftRow) {
            $draftRow->update([
                'shift_id' => $shift?->id,
                'check_in' => Carbon::now(),
                'foto_check_in' => $fotoPath,
                'latitude_in' => $request->latitude,
                'longitude_in' => $request->longitude,
                'status' => $status,
            ]);
        } else {
            Absensi::create([
                'user_id' => $user->id,
                'tanggal' => $absensiDate,
                'shift_id' => $shift?->id,
                'check_in' => Carbon::now(),
                'foto_check_in' => $fotoPath,
                'latitude_in' => $request->latitude,
                'longitude_in' => $request->longitude,
                'status' => $status,
            ]);
        }

        return back()->with('success', 'Check-in berhasil! Selamat bekerja.');
    }

    public function checkOut(Request $request)
    {
        if (!config('attendance.web_enabled', false)) {
            return $this->webError($request, 'Absensi melalui Web dinonaktifkan. Silakan gunakan aplikasi Android RSUD.');
        }

        if ($ipError = $this->checkAllowedWebIp($request)) {
            return $ipError;
        }

        $cameraEnabled = (bool) config('attendance.web_camera_enabled', true);

        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0',
            'foto' => ($cameraEnabled ? 'required' : 'nullable') . '|image|max:3072',
        ]);

        $user = auth()->user();
        $today = Carbon::today()->toDateString();

        $absensi = Absensi::with('shift')
            ->where('user_id', $user->id)
            ->whereDate('tanggal', $today)
            ->whereNotNull('check_in')
            ->whereNull('check_out')
            ->orderBy('id', 'desc')
            ->first();

        if (!$absensi && Carbon::now()->hour < 14) {
            $yesterday = Carbon::yesterday()->toDateString();
            $absensiKemarin = Absensi::with('shift')
                ->where('user_id', $user->id)
                ->whereDate('tanggal', $yesterday)
                ->whereNotNull('check_in')
                ->whereNull('check_out')
                ->orderBy('id', 'desc')
                ->first();
            if ($absensiKemarin && $absensiKemarin->shift) {
                $s = $absensiKemarin->shift;
                $isOvernight = $s->jenis_shift === 'malam'
                    || $s->jam_keluar <= $s->jam_masuk
                    || ($user->isItUnit() && (
                        $s->jenis_shift === 'oncall'
                        || str_contains(strtolower((string) $s->keterangan), 'on-call')
                        || str_contains(strtolower((string) $s->keterangan), 'on call')
                    ));
                if ($isOvernight) {
                    $absensi = $absensiKemarin;
                }
            }
        }

        if (!$absensi) {
            $absensi = Absensi::with('shift')
                ->where('user_id', $user->id)
                ->whereDate('tanggal', $today)
                ->orderBy('id', 'desc')
                ->first();
        }

        if (!$absensi || !$absensi->check_in) {
            return back()->with('error', 'Anda belum melakukan check-in hari ini.');
        }
        if ($absensi->check_out) {
            return back()->with('error', 'Anda sudah melakukan check-out hari ini.');
        }

        $sh = $absensi->shift;
        $isOnCall = $user->isItUnit() && $sh && (
            $sh->jenis_shift === 'oncall'
            || str_contains(strtolower((string) $sh->keterangan), 'on call')
            || str_contains(strtolower((string) $sh->keterangan), 'on-call')
        );

        if (!$isOnCall) {
            if ($request->filled('accuracy') && (float) $request->accuracy > 100) {
                return $this->webError($request, 'Akurasi GPS terlalu rendah (' . round((float) $request->accuracy) . ' meter). Pindah ke area lebih terbuka dan coba lagi.');
            }
            $jarak = $this->hitungJarak($request->latitude, $request->longitude, config("attendance.latitude"), config("attendance.longitude"));
            if ($jarak > config("attendance.radius")) {
                return $this->webError($request, 'Anda berada di luar area absen. Jarak: ' . round($jarak) . ' meter.');
            }
        }

        $fotoPath = $request->hasFile('foto')
            ? $request->file('foto')->store('foto-absensi', 'public')
            : null;
        $absensi->update([
            'check_out' => Carbon::now(),
            'foto_check_out' => $fotoPath,
            'latitude_out' => $request->latitude,
            'longitude_out' => $request->longitude,
        ]);

        return back()->with('success', 'Check-out berhasil! Terima kasih atas kerja keras Anda.');
    }

    private function checkAllowedWebIp(Request $request)
    {
        $raw = trim((string) config('attendance.web_allowed_ips', ''));
        if ($raw === '') {
            return null;
        }
        $allowed = array_values(array_filter(array_map('trim', explode(',', $raw))));
        if (!empty($allowed) && !in_array($request->ip(), $allowed, true)) {
            return $this->webError($request, 'Absensi Web hanya diizinkan dari jaringan WiFi RSUD (IP Anda: ' . $request->ip() . '). Gunakan aplikasi Android RSUD.');
        }
        return null;
    }

    private function webError(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 422);
        }
        return back()->with('error', $message);
    }

    private function hitungJarak($lat1, $lon1, $lat2, $lon2)
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
