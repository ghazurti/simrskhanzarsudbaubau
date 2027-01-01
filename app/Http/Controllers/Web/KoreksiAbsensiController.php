<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\KoreksiAbsensi;
use Illuminate\Http\Request;
use Carbon\Carbon;

class KoreksiAbsensiController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $query = KoreksiAbsensi::with('user');

        if (!$user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        $koreksis = $query->orderBy('tanggal', 'desc')->paginate(15);
        return view('koreksi.index', compact('koreksis'));
    }

    public function store(Request $request)
    {
        $batasJam = config('attendance.koreksi_batas_jam', '22:00');
        if (Carbon::now()->format('H:i') > $batasJam) {
            return back()
                ->with('error', "Pengajuan koreksi absensi hanya dibuka sampai pukul {$batasJam} WITA.")
                ->withInput();
        }

        $request->validate([
            'tanggal' => 'required|date|before_or_equal:today',
            'jam_masuk' => 'nullable|date_format:H:i|required_without:jam_keluar',
            'jam_keluar' => 'nullable|date_format:H:i|required_without:jam_masuk',
            'alasan' => 'required|string|max:500',
        ], [
            'jam_masuk.required_without' => 'Isi minimal salah satu antara Jam Masuk atau Jam Keluar.',
            'jam_keluar.required_without' => 'Isi minimal salah satu antara Jam Masuk atau Jam Keluar.',
        ]);

        // Cegah pengajuan jam di masa depan untuk tanggal hari ini
        if (Carbon::parse($request->tanggal)->isToday()) {
            $now = Carbon::now();
            if ($request->filled('jam_masuk') && Carbon::parse($request->tanggal . ' ' . $request->jam_masuk)->gt($now)) {
                return back()->with('error', 'Jam Masuk tidak boleh melebihi waktu saat ini (' . $now->format('H:i') . ' WITA).')->withInput();
            }
            if ($request->filled('jam_keluar') && Carbon::parse($request->tanggal . ' ' . $request->jam_keluar)->gt($now)) {
                return back()->with('error', 'Jam Keluar tidak boleh melebihi waktu saat ini (' . $now->format('H:i') . ' WITA).')->withInput();
            }
        }

        KoreksiAbsensi::create([
            'user_id' => auth()->id(),
            'tanggal' => $request->tanggal,
            'jam_masuk' => $request->jam_masuk,
            'jam_keluar' => $request->jam_keluar,
            'alasan' => $request->alasan,
        ]);

        return back()->with('success', 'Pengajuan koreksi berhasil dikirim.');
    }

    public function approve(Request $request, KoreksiAbsensi $koreksi)
    {
        if (!auth()->user()->isAdmin()) abort(403);

        $resetCheckout = $request->boolean('reset_checkout');
        $catatan = $request->catatan_admin ?: ($resetCheckout ? 'Disetujui + Reset Absen Pulang' : null);

        $koreksi->update(['status' => 'approved', 'catatan_admin' => $catatan]);

        // Update atau buat data Absensi asli tanpa menghapus jam yang tidak dikoreksi
        $tanggalStr = Carbon::parse($koreksi->tanggal)->format('Y-m-d');
        $absensi = Absensi::where('user_id', $koreksi->user_id)
            ->whereDate('tanggal', $tanggalStr)
            ->orderBy('id', 'desc')
            ->first();

        if (!$absensi) {
            $absensi = new Absensi([
                'user_id' => $koreksi->user_id,
                'tanggal' => $tanggalStr,
            ]);
        }

        if ($koreksi->jam_masuk) {
            $absensi->check_in = Carbon::parse($tanggalStr . ' ' . $koreksi->jam_masuk);
        }

        if ($resetCheckout) {
            $absensi->check_out = null;
            $absensi->foto_check_out = null;
            $absensi->latitude_out = null;
            $absensi->longitude_out = null;
        } elseif ($koreksi->jam_keluar) {
            $absensi->check_out = Carbon::parse($tanggalStr . ' ' . $koreksi->jam_keluar);
        }

        if (!$absensi->status) {
            $absensi->status = 'hadir';
        } elseif (!$resetCheckout) {
            $absensi->status = 'hadir';
        }
        $absensi->save();

        $msg = $resetCheckout
            ? 'Koreksi disetujui & absen pulang berhasil di-reset. Pegawai kini dapat melakukan absen pulang kembali.'
            : 'Koreksi disetujui dan data absensi telah diperbarui.';

        return back()->with('success', $msg);
    }

    public function resetCheckOut(KoreksiAbsensi $koreksi)
    {
        if (!auth()->user()->isAdmin()) abort(403);

        $tanggalStr = Carbon::parse($koreksi->tanggal)->format('Y-m-d');
        $absensi = Absensi::where('user_id', $koreksi->user_id)
            ->whereDate('tanggal', $tanggalStr)
            ->whereNotNull('check_in')
            ->orderBy('id', 'desc')
            ->first();

        if (!$absensi) {
            return back()->with('error', 'Data absensi masuk pegawai pada tanggal tersebut tidak ditemukan.');
        }

        $absensi->update([
            'check_out' => null,
            'foto_check_out' => null,
            'latitude_out' => null,
            'longitude_out' => null,
        ]);

        return back()->with('success', 'Absen pulang ' . ($koreksi->user->name ?? 'pegawai') . ' tanggal ' . Carbon::parse($tanggalStr)->format('d/m/Y') . ' berhasil di-reset. Pegawai dapat absen pulang kembali.');
    }

    public function reject(Request $request, KoreksiAbsensi $koreksi)
    {
        if (!auth()->user()->isAdmin()) abort(403);

        $request->validate(['catatan_admin' => 'required']);

        $koreksi->update([
            'status' => 'rejected',
            'catatan_admin' => $request->catatan_admin
        ]);

        return back()->with('success', 'Pengajuan koreksi ditolak.');
    }

    public function destroy(KoreksiAbsensi $koreksi)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && $koreksi->user_id !== $user->id) {
            abort(403);
        }
        if ($koreksi->status !== 'pending') {
            return back()->with('error', 'Tidak dapat menghapus pengajuan yang sudah diproses.');
        }
        $koreksi->delete();
        return back()->with('success', 'Pengajuan koreksi dihapus.');
    }
}
