<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\AuditLog;
use App\Models\Libur;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AbsensiController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'bulan' => 'nullable|integer|min:1|max:12',
            'tahun' => 'nullable|integer|min:2000|max:2100',
            'user_id' => 'nullable|integer|exists:users,id',
            'status' => 'nullable|in:hadir,terlambat,izin,sakit,alpha',
        ]);

        $user = auth()->user();
        $query = Absensi::with('user', 'shift');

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

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $absensis = $query->orderBy('tanggal', 'desc')->orderBy('id', 'desc')->get();

        // Dukungan pergantian bulan untuk Shift Malam lintas hari (mis. 31 Des 18:00 -> 1 Jan 08:00):
        // Jika sedang melihat bulan berjalan di tanggal 1 sebelum jam 14:00, sertakan shift malam kemarin
        // yang masih terbuka (belum check-out) agar APK Flutter langsung mendeteksi tombol ABSEN PULANG.
        $targetUserId = (!$user->isAdmin()) ? $user->id : ($request->filled('user_id') ? (int) $request->user_id : null);
        if (
            $targetUserId
            && $request->filled('bulan')
            && $request->filled('tahun')
            && (int) $request->bulan === Carbon::now()->month
            && (int) $request->tahun === Carbon::now()->year
            && Carbon::now()->day === 1
            && Carbon::now()->hour < 14
        ) {
            $yesterday = Carbon::yesterday()->toDateString();
            $yesterdayOpen = Absensi::with('user', 'shift')
                ->where('user_id', $targetUserId)
                ->whereDate('tanggal', $yesterday)
                ->whereNotNull('check_in')
                ->whereNull('check_out')
                ->orderBy('id', 'desc')
                ->first();

            if ($yesterdayOpen && $yesterdayOpen->shift && !$absensis->contains('id', $yesterdayOpen->id)) {
                $s = $yesterdayOpen->shift;
                $isOvernight = $s->jenis_shift === 'malam'
                    || $s->jam_keluar <= $s->jam_masuk
                    || $this->isOnCallShift($s, $yesterdayOpen->user);
                if ($isOvernight) {
                    $absensis->push($yesterdayOpen);
                }
            }
        }

        // Kompatibilitas 2 shift/hari untuk APK Flutter lama (.firstOrNull) tanpa rebuild:
        // Jika klien baru mengirim include_all_today=1, kembalikan seluruh baris hari ini apa adanya.
        // Jika klien lama tidak mengirim parameter tersebut dan seluruh absensi hari ini sudah check-out
        // tetapi masih ada jadwal shift ke-2 hari ini yang belum diabsen, tahan sementara baris selesai hari ini.
        if ($targetUserId && !$request->boolean('include_all_today')) {
            $today = Carbon::today()->toDateString();
            $todayRows = $absensis->filter(function (Absensi $a) use ($today) {
                $tgl = $a->tanggal instanceof Carbon ? $a->tanggal->format('Y-m-d') : substr((string) $a->tanggal, 0, 10);
                return $tgl === $today;
            });

            $hasOpenToday = $todayRows->contains(fn(Absensi $a) => $a->check_in && !$a->check_out);
            if (!$hasOpenToday && $todayRows->isNotEmpty() && $todayRows->count() < 2) {
                $usedShiftIds = $todayRows->pluck('shift_id')->filter()->values()->all();
                $hasNextShift = Shift::where('user_id', $targetUserId)
                    ->whereDate('tanggal', $today)
                    ->when(!empty($usedShiftIds), fn($q) => $q->whereNotIn('id', $usedShiftIds))
                    ->exists();

                if ($hasNextShift) {
                    $absensis = $absensis->reject(function (Absensi $a) use ($today) {
                        $tgl = $a->tanggal instanceof Carbon ? $a->tanggal->format('Y-m-d') : substr((string) $a->tanggal, 0, 10);
                        return $tgl === $today && $a->check_in && $a->check_out;
                    })->values();
                }
            }
        }

        return response()->json($absensis);
    }

    public function checkIn(Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'foto' => 'nullable|image|max:3072',
            'shift_id' => 'nullable|exists:shifts,id',
            'is_mocked' => 'nullable|boolean',
            'accuracy' => 'nullable|numeric|min:0',
        ]);

        $user = auth()->user();
        $today = Carbon::today()->toDateString();

        $todayAbsensis = Absensi::where('user_id', $user->id)
            ->whereDate('tanggal', $today)
            ->orderBy('id', 'desc')
            ->get();

        $openAbsensi = $todayAbsensis->first(fn(Absensi $a) => $a->check_in && !$a->check_out);
        if ($openAbsensi) {
            return response()->json(['message' => 'Anda masih memiliki shift aktif yang belum absen pulang. Silakan absen pulang terlebih dahulu.'], 422);
        }

        $completedToday = $todayAbsensis->filter(fn(Absensi $a) => $a->check_in !== null);
        if ($completedToday->count() >= 2) {
            return response()->json(['message' => 'Anda sudah menyelesaikan maksimal 2 shift absensi hari ini.'], 422);
        }

        $usedShiftIds = $completedToday->pluck('shift_id')->filter()->values()->all();

        // Cari jadwal shift hari ini yang belum dipakai absen
        $shift = null;
        if ($request->filled('shift_id')) {
            $candidate = Shift::where('id', $request->shift_id)
                ->where('user_id', $user->id)
                ->whereDate('tanggal', $today)
                ->first();
            if (!$candidate) {
                return response()->json(['message' => 'Jadwal shift yang dipilih tidak ditemukan untuk hari ini.'], 422);
            }
            if (in_array($candidate->id, $usedShiftIds, true)) {
                return response()->json(['message' => 'Shift ' . ucfirst($candidate->jenis_shift) . ' hari ini sudah digunakan untuk absen.'], 422);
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

        // Dukungan Check-In Shift Malam lintas hari lewat tengah malam (00:00 - 11:59):
        // Jika hari ini tidak ada shift tetapi ada Shift Malam kemarin yang belum dipakai absen dan masih dalam jamnya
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
        $isOnCall = $this->isOnCallShift($shift, $user);

        if ($securityError = $this->validateLocationSecurity($request, 'check_in', !$isOnCall)) {
            return $securityError;
        }

        if ($completedToday->isNotEmpty() && !$shift) {
            return response()->json(['message' => 'Anda sudah melakukan absen masuk hari ini. Untuk absen shift ke-2, tambahkan jadwal shift kedua terlebih dahulu.'], 422);
        }

        $fotoPath = $request->hasFile('foto')
            ? $request->file('foto')->store('foto-absensi', 'public')
            : null;

        // Pegawai shift murni (bukan Hybrid / IT) wajib memiliki jadwal shift
        if ($user->jenis_absensi === 'shift' && !$user->isHybrid() && !$shift) {
            return response()->json(['message' => 'Anda belum memiliki jadwal shift hari ini. Silakan tambahkan jadwal shift terlebih dahulu.'], 422);
        }

        // Jika tidak ada shift hari ini, terapkan aturan jam kantor Normal (Senin-Jumat 07:30-16:00)
        if (!$shift) {
            $hariIni = Carbon::today()->dayOfWeek;
            if (in_array($hariIni, config('attendance.hari_libur'))) {
                $pesanLibur = $user->isItUnit()
                    ? 'Hari ini adalah akhir pekan (Sabtu/Minggu). Khusus IT/SIMRS yang bertugas On-Call atau Shift, silakan input jadwal Shift terlebih dahulu di menu Jadwal Shift.'
                    : 'Hari ini adalah hari libur. Absensi tidak tersedia.';
                return response()->json(['message' => $pesanLibur], 422);
            }
            $liburNasional = Libur::whereDate('tanggal', Carbon::today())->first();
            if ($liburNasional) {
                $pesanNas = $user->isItUnit()
                    ? 'Hari ini libur nasional (' . $liburNasional->nama_libur . '). Jika Anda piket On-Call IT, silakan input jadwal Shift terlebih dahulu.'
                    : 'Hari ini adalah hari libur nasional: ' . $liburNasional->nama_libur . '. Absensi tidak tersedia.';
                return response()->json(['message' => $pesanNas], 422);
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

        // Jika ada baris draf tanpa check_in (misal belum diisi) untuk shift ini, perbarui; selain itu buat baris baru agar Shift 1 tidak tertimpa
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
            $absensi = $draftRow->fresh();
        } else {
            $absensi = Absensi::create([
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

        return response()->json(['message' => 'Absen masuk berhasil', 'absensi' => $absensi], 201);
    }

    public function checkOut(Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'foto' => 'nullable|image|max:3072',
            'is_mocked' => 'nullable|boolean',
            'accuracy' => 'nullable|numeric|min:0',
        ]);

        $user = auth()->user();
        $today = Carbon::today()->toDateString();

        // Prioritaskan absensi hari ini yang masih terbuka (belum check-out)
        $absensi = Absensi::with('shift')
            ->where('user_id', $user->id)
            ->whereDate('tanggal', $today)
            ->whereNotNull('check_in')
            ->whereNull('check_out')
            ->orderBy('id', 'desc')
            ->first();

        // Dukungan Shift Malam lintas hari: bila hari ini belum ada yang terbuka, cek shift malam kemarin yang belum check-out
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
                    || $this->isOnCallShift($s, $user);
                if ($isOvernight) {
                    $absensi = $absensiKemarin;
                }
            }
        }

        // Jika tidak ada yang terbuka, ambil baris terakhir hari ini agar pesan error tepat (belum masuk vs sudah pulang)
        if (!$absensi) {
            $absensi = Absensi::with('shift')
                ->where('user_id', $user->id)
                ->whereDate('tanggal', $today)
                ->orderBy('id', 'desc')
                ->first();
        }

        $isOnCall = $this->isOnCallShift($absensi?->shift, $user);
        if ($securityError = $this->validateLocationSecurity($request, 'check_out', !$isOnCall)) {
            return $securityError;
        }

        if (!$absensi || !$absensi->check_in) {
            return response()->json(['message' => 'Anda belum melakukan absen masuk hari ini'], 422);
        }

        if ($absensi->check_out) {
            return response()->json(['message' => 'Anda sudah melakukan absen pulang hari ini'], 422);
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

        return response()->json(['message' => 'Absen pulang berhasil', 'absensi' => $absensi]);
    }

    public function rekap(Request $request)
    {
        $request->validate([
            'bulan' => 'nullable|integer|min:1|max:12',
            'tahun' => 'nullable|integer|min:2000|max:2100',
            'user_id' => 'nullable|integer|exists:users,id',
        ]);

        $user = auth()->user();
        $bulan = $request->get('bulan', Carbon::now()->month);
        $tahun = $request->get('tahun', Carbon::now()->year);
        $userId = $user->isAdmin() ? ($request->get('user_id', $user->id)) : $user->id;

        $absensis = Absensi::where('user_id', $userId)
            ->whereMonth('tanggal', $bulan)
            ->whereYear('tanggal', $tahun)
            ->get();

        $rekap = [
            'hadir' => $absensis->where('status', 'hadir')->count(),
            'terlambat' => $absensis->where('status', 'terlambat')->count(),
            'izin' => $absensis->where('status', 'izin')->count(),
            'sakit' => $absensis->where('status', 'sakit')->count(),
            'alpha' => $absensis->where('status', 'alpha')->count(),
            'total' => $absensis->count(),
        ];

        return response()->json(['rekap' => $rekap, 'detail' => $absensis]);
    }

    private function isOnCallShift(?Shift $shift, $user = null): bool
    {
        if (!$shift || !$user || !$user->isItUnit()) {
            return false;
        }
        $ket = strtolower((string) $shift->keterangan);
        return $shift->jenis_shift === 'oncall'
            || str_contains($ket, 'on call')
            || str_contains($ket, 'on-call');
    }

    private function validateLocationSecurity(Request $request, string $aksi, bool $enforceRadius = true)
    {
        $user = auth()->user();

        if ($request->boolean('is_mocked')) {
            try {
                AuditLog::create([
                    'user_id' => $user?->id,
                    'aksi' => 'fake_gps_' . $aksi,
                    'model' => 'Absensi',
                    'model_id' => null,
                    'data_lama' => null,
                    'data_baru' => [
                        'latitude' => $request->latitude,
                        'longitude' => $request->longitude,
                        'accuracy' => $request->accuracy,
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            } catch (\Throwable $e) {
            }

            return response()->json([
                'message' => 'Lokasi palsu (Fake GPS) terdeteksi. Percobaan ini telah dicatat oleh sistem.',
            ], 422);
        }

        if ($request->filled('accuracy') && (float) $request->accuracy > 100) {
            return response()->json([
                'message' => 'Akurasi GPS terlalu rendah (' . round((float) $request->accuracy) . ' meter). Pindah ke area lebih terbuka dan coba lagi.',
            ], 422);
        }

        if ($enforceRadius) {
            $locLat = config('attendance.latitude');
            $locLng = config('attendance.longitude');
            $radius = config('attendance.radius');
            $jarak = $this->hitungJarak($request->latitude, $request->longitude, $locLat, $locLng);

            if ($jarak > $radius) {
                return response()->json([
                    'message' => 'Anda berada di luar area absen. Jarak: ' . round($jarak) . ' meter',
                ], 422);
            }
        }

        return null;
    }

    private function hitungJarak($lat1, $lon1, $lat2, $lon2)
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return $r * $c;
    }
}
