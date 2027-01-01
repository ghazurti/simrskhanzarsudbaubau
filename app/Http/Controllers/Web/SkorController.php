<?php

namespace App\Http\Controllers\Web;

use App\Exports\SkorExport;
use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class SkorController extends Controller
{
    /**
     * Kriteria pemotongan skor kehadiran berdasarkan dokumen resmi
     */
    const KRITERIA = [
        'KT1' => ['label' => 'Terlambat hadir / Pulang sebelum waktunya (1 - 30 menit)',                                        'persen' => 0.25],
        'KT2' => ['label' => 'Terlambat hadir / Pulang sebelum waktunya (31 - 60) menit',                                       'persen' => 0.5],
        'KT3' => ['label' => 'Terlambat hadir / Pulang sebelum waktunya (61 - 90) menit',                                       'persen' => 0.75],
        'KT4' => ['label' => 'Terlambat / Pulang sebelum waktunya (> 90) menit',                                                'persen' => 1],
        'KT5' => ['label' => 'Tidak melakukan absen pulang',                                                                     'persen' => 0.25],
        'KT6' => ['label' => 'Tidak hadir bekerja dan/atau tidak melakukan absensi dalam 1 (satu) hari',                        'persen' => 3],
    ];

    public function index(Request $request)
    {
        $authUser = auth()->user();
        $bulan    = (int) $request->get('bulan', Carbon::now()->month);
        $tahun    = (int) $request->get('tahun', Carbon::now()->year);
        $unit     = $request->get('unit');
        $jenis    = $this->normalizeJenis($request->get('jenis'));

        if ($authUser->isAdmin()) {
            $userId   = $request->get('user_id');
            $pegawaiQuery = User::whereIn('role', ['pegawai', 'kepala_unit', 'admin'])
                ->when($unit, fn($q) => $q->where('unit', $unit));
            self::applyJenisFilterToUsers($pegawaiQuery, $jenis, $bulan, $tahun);
            $pegawais = $pegawaiQuery->orderBy('name')->get();
            $units   = User::whereNotNull('unit')
                ->distinct()->orderBy('unit')->pluck('unit');
            $pegawai = $userId ? $pegawais->firstWhere('id', (int) $userId) : null;
        } elseif ($authUser->isKepalaUnit()) {
            $userId   = $request->get('user_id');
            $unit     = $authUser->unit; // Force to their own unit
            $pegawaiQuery = User::whereIn('role', ['pegawai', 'kepala_unit', 'admin'])
                ->where('unit', $unit);
            self::applyJenisFilterToUsers($pegawaiQuery, $jenis, $bulan, $tahun);
            $pegawais = $pegawaiQuery->orderBy('name')->get();
            $units    = collect([$unit]);
            $pegawai  = $userId ? $pegawais->firstWhere('id', (int) $userId) : null;
        } else {
            $pegawai  = $authUser;
            $pegawais = collect([$pegawai]);
            $units    = collect();
        }

        $skor = $pegawai ? $this->hitungSkor($pegawai, $bulan, $tahun, null, $jenis) : null;
        $pejabatPenilai = User::where('role', 'admin')->first();

        return view('laporan.skor', compact('pegawais', 'pegawai', 'skor', 'bulan', 'tahun', 'pejabatPenilai', 'unit', 'units', 'jenis'));
    }

    public function exportExcel(Request $request)
    {
        try {
            $authUser = auth()->user();
            $bulan  = (int) $request->get('bulan', Carbon::now()->month);
            $tahun  = (int) $request->get('tahun', Carbon::now()->year);
            $unit   = $request->get('unit');
            $jenis  = $this->normalizeJenis($request->get('jenis'));

            if ($authUser->isKepalaUnit()) {
                $unit = $authUser->unit;
            }

            $namaBulan = Carbon::create($tahun, $bulan)->locale('id')->isoFormat('MMMM-YYYY');
            $filename  = 'skor-kehadiran-'
                . ($unit ? strtolower(str_replace(' ', '-', $unit)) . '-' : '')
                . ($jenis ? $jenis . '-' : '')
                . $namaBulan . '.xlsx';

            return Excel::download(new SkorExport($bulan, $tahun, $unit, $jenis), $filename);
        } catch (\Throwable $e) {
            Log::error('Error Export Excel Skor (Fatal): ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            
            return back()->with('error', 'Terjadi kesalahan sistem saat mengekspor Excel: ' . $e->getMessage());
        }
    }

    public function cetak(Request $request)
    {
        $authUser = auth()->user();
        $bulan    = (int) $request->get('bulan', Carbon::now()->month);
        $tahun    = (int) $request->get('tahun', Carbon::now()->year);
        $jenis    = $this->normalizeJenis($request->get('jenis'));
        
        if ($authUser->isAdmin()) {
            $userId = $request->get('user_id', $authUser->id);
        } elseif ($authUser->isKepalaUnit()) {
            $userId = $request->get('user_id');
            // Ensure the user being printed is in the same unit
            $pegawaiInUnit = User::where('unit', $authUser->unit)->where('id', $userId)->first();
            if (!$pegawaiInUnit) {
                abort(403, 'Anda tidak memiliki akses ke data pegawai ini.');
            }
        } else {
            $userId = $authUser->id;
        }

        $pegawai = User::findOrFail($userId);

        if (!$authUser->isAdminOrKepalaUnit() && $pegawai->id !== $authUser->id) {
            abort(403);
        }

        $skor = $this->hitungSkor($pegawai, $bulan, $tahun, null, $jenis);
        $pejabatPenilai = User::where('role', 'admin')->first();

        return view('laporan.skor-cetak', compact('pegawai', 'skor', 'bulan', 'tahun', 'pejabatPenilai', 'jenis'));
    }

    public function normalizeJenis(?string $jenis): ?string
    {
        $val = strtolower(trim((string) $jenis));
        return in_array($val, ['normal', 'shift', 'oncall'], true) ? $val : null;
    }

    public static function applyJenisFilterToUsers($query, ?string $jenis, int $bulan, int $tahun): void
    {
        if (!$jenis) {
            return;
        }

        $onCallConstraint = function ($sq) {
            $sq->where('jenis_shift', 'oncall')
                ->orWhereRaw('LOWER(COALESCE(keterangan, "")) LIKE ?', ['%on call%'])
                ->orWhereRaw('LOWER(COALESCE(keterangan, "")) LIKE ?', ['%on-call%'])
                ->orWhereRaw('LOWER(COALESCE(keterangan, "")) LIKE ?', ['%oncall%']);
        };

        if ($jenis === 'normal') {
            $query->where(function ($q) use ($bulan, $tahun) {
                $q->whereNull('jenis_absensi')
                    ->orWhere('jenis_absensi', 'normal')
                    ->orWhereHas('absensis', function ($aq) use ($bulan, $tahun) {
                        $aq->whereMonth('tanggal', $bulan)
                            ->whereYear('tanggal', $tahun)
                            ->whereNull('shift_id');
                    });
            });
        } elseif ($jenis === 'shift') {
            $query->where(function ($q) use ($bulan, $tahun, $onCallConstraint) {
                $q->where('jenis_absensi', 'shift')
                    ->orWhereHas('absensis', function ($aq) use ($bulan, $tahun, $onCallConstraint) {
                        $aq->whereMonth('tanggal', $bulan)
                            ->whereYear('tanggal', $tahun)
                            ->whereNotNull('shift_id')
                            ->whereHas('shift', fn($sq) => $sq->whereNot($onCallConstraint));
                    });
            });
        } elseif ($jenis === 'oncall') {
            $query->where(function ($q) use ($bulan, $tahun, $onCallConstraint) {
                $q->whereHas('shifts', function ($sq) use ($bulan, $tahun, $onCallConstraint) {
                    $sq->whereMonth('tanggal', $bulan)
                        ->whereYear('tanggal', $tahun)
                        ->where($onCallConstraint);
                })->orWhereHas('absensis', function ($aq) use ($bulan, $tahun, $onCallConstraint) {
                    $aq->whereMonth('tanggal', $bulan)
                        ->whereYear('tanggal', $tahun)
                        ->whereHas('shift', $onCallConstraint);
                });
            });
        }
    }

    public static function filterAbsensisByJenis($absensis, ?string $jenis)
    {
        if (!$jenis) {
            return $absensis;
        }

        return $absensis->filter(function (Absensi $a) use ($jenis) {
            $isOnCall = $a->shift && $a->shift->isOnCall();

            if ($jenis === 'normal') {
                return $a->shift_id === null;
            }
            if ($jenis === 'shift') {
                return $a->shift_id !== null && !$isOnCall;
            }
            if ($jenis === 'oncall') {
                return $isOnCall;
            }

            return true;
        })->values();
    }

    /**
     * Hitung skor kehadiran pegawai berdasarkan data absensi
     */
    public function hitungSkor(User $pegawai, int $bulan, int $tahun, $absensis = null, ?string $jenis = null): array
    {
        if ($absensis === null) {
            $absensis = Absensi::with('shift')
                ->where('user_id', $pegawai->id)
                ->whereMonth('tanggal', $bulan)
                ->whereYear('tanggal', $tahun)
                ->get();
        }

        $absensis = self::filterAbsensisByJenis($absensis, $jenis);

        $kt = [
            'KT1' => 0, 'KT2' => 0, 'KT3' => 0, 'KT4' => 0,
            'KT5' => 0, 'KT6' => 0,
        ];
        
        $detailHari = [];

        foreach ($absensis as $a) {
            $hariTL  = 0;
            $hariPSW = 0;

            // KT6: Alpha / tidak hadir
            if ($a->status === 'alpha') {
                $kt['KT6']++;
                $detailHari[$a->tanggal->format('Y-m-d')] = ['tl' => 0, 'psw' => 0, 'status' => 'alpha'];
                continue;
            }

            // KT5: Ada check-in tapi tidak check-out (hanya untuk tanggal yang sudah lewat, bukan hari ini)
            if (
                $a->check_in
                && !$a->check_out
                && $a->tanggal->isBefore(Carbon::today())
                && $a->status !== 'izin'
                && $a->status !== 'sakit'
            ) {
                $kt['KT5']++;
            }

            $tglStr = $a->tanggal->format('Y-m-d');
            $hariKe = $a->tanggal->dayOfWeek;
            $jamKantorHari = config('attendance.jam_kantor')[$hariKe] ?? null;
            $toleransi = $a->shift
                ? (int) config('attendance.toleransi_menit', 31)
                : (int) config('attendance.toleransi_normal_menit', 31);

            $isOnCall = $a->shift && $a->shift->isOnCall();

            $strMasuk = $a->shift ? $a->shift->jam_masuk : ($jamKantorHari['masuk'] ?? null);
            $strKeluar = $a->shift ? $a->shift->jam_keluar : ($jamKantorHari['keluar'] ?? null);

            // 1. Hitung TL (Terlambat) — selaras dengan toleransi keterlambatan (default 15 menit)
            if ($a->check_in && $strMasuk && !$isOnCall) {
                $jamMasuk = Carbon::parse($tglStr . ' ' . $strMasuk);
                $checkIn  = Carbon::parse($a->check_in);
                $menitTL  = (int) floor($jamMasuk->diffInMinutes($checkIn, false));

                if ($menitTL > $toleransi) {
                    $hariTL = $menitTL;
                    $this->assignTier($menitTL, $kt);
                }
            }

            // 2. Hitung PSW (Pulang Sebelum Waktunya)
            if ($a->check_out && $strKeluar && !$isOnCall) {
                $jamKeluar = Carbon::parse($tglStr . ' ' . $strKeluar);
                if ($strMasuk) {
                    $jamMasukRef = Carbon::parse($tglStr . ' ' . $strMasuk);
                    if ($jamKeluar->lte($jamMasukRef)) {
                        $jamKeluar->addDay(); // Shift malam lintas hari
                    }
                }
                $checkOut = Carbon::parse($a->check_out);
                $menitPSW = (int) floor($checkOut->diffInMinutes($jamKeluar, false));

                if ($menitPSW > 0) {
                    $hariPSW = $menitPSW;
                    $this->assignTier($menitPSW, $kt);
                }
            }

            $detailHari[$a->tanggal->format('Y-m-d')] = [
                'tl'     => $hariTL,
                'psw'    => $hariPSW,
                'status' => $a->status
            ];
        }

        // Hitung potongan dan total
        $detail = [];
        $totalPotongan = 0;

        foreach (self::KRITERIA as $kode => $info) {
            $kali    = $kt[$kode];
            $jumlah  = round($kali * $info['persen'], 2);
            $totalPotongan += $jumlah;

            $detail[$kode] = [
                'label'  => $info['label'],
                'persen' => $info['persen'],
                'kali'   => $kali,
                'jumlah' => $jumlah,
            ];
        }

        $skorAkhir = max(0, round(100 - $totalPotongan, 2));

        return [
            'detail'        => $detail,
            'total_potongan'=> round($totalPotongan, 2),
            'skor_akhir'    => $skorAkhir,
            'total_hadir'   => $absensis->whereIn('status', ['hadir', 'terlambat'])->count(),
            'total_alpha'   => $absensis->where('status', 'alpha')->count(),
            'total_izin'    => $absensis->whereIn('status', ['izin', 'sakit'])->count(),
            'hari'          => $detailHari,
        ];
    }

    /**
     * Masukkan durasi (menit) ke tier KT1-KT4
     */
    private function assignTier(int $menit, &$kt)
    {
        if ($menit > 90) {
            $kt['KT4']++;
        } elseif ($menit > 60) {
            $kt['KT3']++;
        } elseif ($menit > 30) {
            $kt['KT2']++;
        } elseif ($menit > 0) {
            $kt['KT1']++;
        }
    }
}
