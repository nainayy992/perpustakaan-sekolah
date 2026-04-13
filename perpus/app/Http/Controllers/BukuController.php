<?php

namespace App\Http\Controllers;

use App\Models\Buku;
use App\Models\Kategori;
use Illuminate\Http\Request;

class BukuController extends Controller
{
    /**
     * Display student dashboard with recommendations.
     */
    public function dashboard()
    {
        // 4 Specific books requested by user
        $recommendedBooks = Buku::whereIn('foto', [
            'bukan 350 tahun.jpg',
            'home for allie.jpg',
            'van der wijck.jpg',
            'hujan.jpg'
        ])->get();

        // Count active loans for the current student
        $user = auth()->user();
        $siswa = \App\Models\Siswa::where('nis', $user->nis)->first();
        $activeLoansCount = 0;
        
        if ($siswa) {
            $activeLoansCount = \Illuminate\Support\Facades\DB::table('peminjaman')
                ->where('id_siswa', $siswa->id_siswa)
                ->where('status', 'Dipinjam')
                ->count();
        }

        return view('siswa.dashboard', compact('recommendedBooks', 'activeLoansCount'));
    }

    /**
     * Display search page with filters.
     */
    public function cari(Request $request)
    {
        $query = Buku::query();

        // Search by title or author
        if ($request->has('search') && !empty($request->search)) {
            $query->where(function($q) use ($request) {
                $q->where('judul_buku', 'like', '%' . $request->search . '%')
                  ->orWhere('pengarang', 'like', '%' . $request->search . '%');
            });
        }

        // Filter by category
        if ($request->has('kategori') && is_array($request->kategori)) {
            $query->whereIn('id_kategori', $request->kategori);
        }

        $buku = $query->with('kategori')->get();
        $kategori = Kategori::whereIn('nama_kategori', ['Fiksi', 'Sejarah'])->get();

        return view('siswa.cari_buku', compact('buku', 'kategori'));
    }

    /**
     * Display book details (JSON for modal).
     */
    public function show($id)
    {
        $buku = Buku::with('kategori')->findOrFail($id);
        return response()->json($buku);
    }

    /**
     * Borrow a book.
     */
    public function pinjam(Request $request, $id)
    {
        $buku = Buku::findOrFail($id);

        if ($buku->stok <= 0) {
            return response()->json(['success' => false, 'message' => 'Stok buku habis.'], 400);
        }

        // Get authenticated user (Siswa)
        $user = auth()->user();
        $siswa = \App\Models\Siswa::where('nis', $user->nis)->first();

        if (!$siswa) {
            $user_info = $user ? "ID: {$user->id}, NIS: [{$user->nis}]" : "NULL";
            $siswa_exists = \App\Models\Siswa::where('nis', $user->nis)->exists();
            \Illuminate\Support\Facades\Log::error("Borrowing Error - User: $user_info, Siswa Exists in DB: " . ($siswa_exists ? 'YES' : 'NO'));
            return response()->json(['success' => false, 'message' => 'Data siswa tidak ditemukan.'], 404);
        }

        // Check if student already has an active loan for this book
        $existingLoan = \Illuminate\Support\Facades\DB::table('peminjaman')
            ->join('detail_peminjaman', 'peminjaman.id_peminjaman', '=', 'detail_peminjaman.id_peminjaman')
            ->where('peminjaman.id_siswa', $siswa->id_siswa)
            ->where('detail_peminjaman.id_buku', $id)
            ->where('peminjaman.status', 'Dipinjam')
            ->exists();

        if ($existingLoan) {
            return response()->json(['success' => false, 'message' => 'Anda sudah meminjam buku ini dan belum dikembalikan.'], 400);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($buku, $siswa) {
            // 1. Create Peminjaman record
            $peminjamanId = \Illuminate\Support\Facades\DB::table('peminjaman')->insertGetId([
                'id_siswa' => $siswa->id_siswa,
                'tanggal_pinjam' => now(),
                'tanggal_kembali' => now()->addDays(7), // Default 7 days
                'status' => 'Dipinjam',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 2. Create Detail Peminjaman
            \Illuminate\Support\Facades\DB::table('detail_peminjaman')->insert([
                'id_peminjaman' => $peminjamanId,
                'id_buku' => $buku->id_buku,
                'jumlah' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 3. Update Book Stock
            $buku->decrement('stok');
        });

        return response()->json(['success' => true, 'message' => 'Buku berhasil dipinjam.']);
    }

    /**
     * Display student's borrowing history.
     */
    public function peminjaman()
    {
        $user = auth()->user();
        $siswa = \App\Models\Siswa::where('nis', $user->nis)->first();

        if (!$siswa) {
            return redirect()->back()->with('error', 'Data siswa tidak ditemukan.');
        }

        $peminjaman = \Illuminate\Support\Facades\DB::table('peminjaman')
            ->join('detail_peminjaman', 'peminjaman.id_peminjaman', '=', 'detail_peminjaman.id_peminjaman')
            ->join('buku', 'detail_peminjaman.id_buku', '=', 'buku.id_buku')
            ->where('peminjaman.id_siswa', $siswa->id_siswa)
            ->select('peminjaman.*', 'buku.judul_buku', 'buku.id_buku', 'detail_peminjaman.jumlah')
            ->orderBy('peminjaman.created_at', 'desc')
            ->get();

        return view('siswa.peminjaman', compact('peminjaman'));
    }

    /**
     * Return a borrowed book.
     */
    public function kembalikan(Request $request, $id_peminjaman)
    {
        $peminjaman = \Illuminate\Support\Facades\DB::table('peminjaman')
            ->where('id_peminjaman', $id_peminjaman)
            ->first();

        if (!$peminjaman || $peminjaman->status === 'Dikembalikan') {
            return response()->json(['success' => false, 'message' => 'Data peminjaman tidak valid atau sudah dikembalikan.'], 400);
        }

        $detail = \Illuminate\Support\Facades\DB::table('detail_peminjaman')
            ->where('id_peminjaman', $id_peminjaman)
            ->first();

        if (!$detail) {
            return response()->json(['success' => false, 'message' => 'Detail peminjaman tidak ditemukan.'], 404);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($id_peminjaman, $detail) {
            // 1. Update status
            \Illuminate\Support\Facades\DB::table('peminjaman')
                ->where('id_peminjaman', $id_peminjaman)
                ->update(['status' => 'Dikembalikan', 'updated_at' => now()]);

            // 2. Increase stock
            Buku::where('id_buku', $detail->id_buku)->increment('stok');
        });

        return response()->json(['success' => true, 'message' => 'Buku berhasil dikembalikan.']);
    }
}
