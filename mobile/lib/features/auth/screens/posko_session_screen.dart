import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/data/session_manager.dart';
import 'package:mobile/features/sync/screens/sync_queue_screen.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';
import 'package:mobile/features/work_orders/screens/work_order_live_screen.dart';

/// Layar Akun sementara (belum mengikuti desain): identitas dari server,
/// roster kru khusus POSKO, dan logout. Dipakai semua role.
class PoskoSessionScreen extends StatefulWidget {
  const PoskoSessionScreen({
    super.key,
    required this.session,
    required this.auth,
  });

  final FieldSession session;
  final FieldAuth auth;

  @override
  State<PoskoSessionScreen> createState() => _PoskoSessionScreenState();
}

class _PoskoSessionScreenState extends State<PoskoSessionScreen> {
  bool _loggingOut = false;
  String? _error;

  /// Bila ada laporan offline belum terkirim, minta konfirmasi dan jelaskan
  /// bahwa laporan itu TIDAK dihapus.
  Future<bool> _confirmPending(int? pending) async {
    if (pending == 0) return true;
    final ok = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Laporan belum terkirim'),
        content: Text(
          pending == null
              ? 'Antrean laporan di HP ini tidak dapat diperiksa. Laporan yang '
                    'tersimpan tidak dihapus dan akan dikirim setelah akun ini '
                    'login kembali di HP ini.'
              : 'Ada $pending laporan yang belum terkirim ke server. Laporan tidak '
                    'dihapus dan akan dikirim setelah akun ini login kembali di HP ini. '
                    'Akun lain tidak dapat melihat atau mengirimnya.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Batal'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Tetap logout'),
          ),
        ],
      ),
    );
    return ok ?? false;
  }

  Future<void> _logout() async {
    if (_loggingOut) return;
    final manager = AppScope.of(context).sessionManager(widget.auth);
    setState(() {
      _loggingOut = true;
      _error = null;
    });
    try {
      final pending = await manager.pendingReports(widget.session);
      if (!mounted || !await _confirmPending(pending)) return;

      final result = await manager.logout(widget.session);
      if (!mounted) return;
      switch (result) {
        case LogoutFailed(:final message):
          setState(() => _error = message);
        case LoggedOut():
          Navigator.of(context).pushAndRemoveUntil(
            MaterialPageRoute<void>(
              builder: (_) => LoginScreen(auth: widget.auth),
            ),
            (_) => false,
          );
      }
    } on Exception {
      if (mounted) {
        setState(
          () => _error = 'Logout gagal. Coba lagi saat jaringan tersedia.',
        );
      }
    } finally {
      if (mounted) setState(() => _loggingOut = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = widget.session;
    final isPosko = session.role == FieldRole.posko;
    return Scaffold(
      appBar: AppBar(title: const Text('Profil')),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(20),
          children: [
            const Text(
              'Login Laravel berhasil',
              style: TextStyle(fontSize: 23, fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 8),
            const Text(
              'Layar pilot API. Data WO dan PASILA belum ditampilkan di sini.',
            ),
            const SizedBox(height: 20),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('Akun: ${session.username}'),
                    Text('Role: ${session.role?.apiValue ?? '-'}'),
                    Text('Tim: ${session.teamName}'),
                    if (session.poskoName != null)
                      Text('Posko: ${session.poskoName}'),
                    Text('Petugas aktif: ${session.personnelCount}'),
                    if (isPosko) ...[
                      Text(
                        'Roster lengkap: ${session.rosterComplete ? 'Ya' : 'Tidak'}',
                      ),
                      Text(
                        session.rotationConfigured
                            ? 'Rotasi: aktif'
                            : 'Rotasi: belum berlaku / belum terkonfigurasi',
                      ),
                    ],
                  ],
                ),
              ),
            ),
            // Pasangan kru dan rotasi hanya berlaku untuk POSKO.
            if (isPosko) ...[
              const SizedBox(height: 16),
              const Text(
                'Daftar pasangan dari server',
                style: TextStyle(fontSize: 17, fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 8),
              if (session.crews.isEmpty)
                const Text('Belum ada data pasangan yang bisa ditampilkan.'),
            ],
            for (final crew in isPosko ? session.crews : const [])
              Card(
                child: ListTile(
                  title: Text(
                    (crew['label'] ?? 'Tim ${crew['number']}').toString(),
                  ),
                  subtitle: Text(
                    crew['is_complete'] == true
                        ? '2 petugas terdaftar'
                        : 'Susunan pasangan belum lengkap',
                  ),
                ),
              ),
            if (_error != null) ...[
              const SizedBox(height: 16),
              Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            ],
            const SizedBox(height: 20),
            // Antrean laporan offline akun ini (semua role).
            OutlinedButton.icon(
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => SyncQueueScreen(ownerKey: session.accountKey),
                ),
              ),
              icon: const Icon(Icons.sync_rounded),
              label: const Text('Antrean kiriman'),
            ),
            const SizedBox(height: 12),
            if (isPosko)
              OutlinedButton.icon(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => WorkOrderLiveScreen(token: session.token),
                  ),
                ),
                icon: const Icon(Icons.assignment_outlined),
                label: const Text('Lihat WO asli dari Laravel'),
              ),
            const SizedBox(height: 12),
            FilledButton(
              onPressed: _loggingOut ? null : _logout,
              child: Text(_loggingOut ? 'Keluar...' : 'Logout dari server'),
            ),
            const SizedBox(height: 12),
            const Text(
              'Sesi tersimpan terenkripsi di HP ini, jadi aplikasi tetap masuk '
              'setelah ditutup. Logout melalui tombol di atas agar token '
              'dicabut dari server; laporan yang belum terkirim tidak dihapus.',
              style: TextStyle(fontSize: 12),
            ),
          ],
        ),
      ),
    );
  }
}
