import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// P0 yang sudah sah ditugaskan POSKO, dibaca dari endpoint khusus backend.
/// Eksekusi dan detail WO tetap menggunakan alur WO bersama.
class P0Screen extends StatefulWidget {
  const P0Screen({super.key, required this.session, this.source, this.workOrders});

  final FieldSession session;
  final PoskoOpsSource? source;
  final WorkOrderSource? workOrders;

  @override
  State<P0Screen> createState() => _P0ScreenState();
}

class _P0ScreenState extends State<P0Screen> {
  late final _source = widget.source ??
      AppScope.of(context).poskoOpsFor(widget.session.token);
  late final _workOrders = widget.workOrders ??
      AppScope.of(context).workOrdersFor(widget.session);
  List<P0Summary> _items = const [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() { _loading = true; _error = null; });
    try {
      final items = await _source.p0Items();
      if (mounted) setState(() => _items = items);
    } on Object catch (e) {
      if (mounted) setState(() => _error = readErrorFrom(e).message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _open(P0Summary p0) async {
    try {
      final pages = await Future.wait([
        _workOrders.active(),
        _workOrders.history(),
      ]);
      final item = pages.expand((page) => page).where((wo) => wo.id == p0.workOrderId).firstOrNull;
      if (!mounted) return;
      if (item == null) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('WO P0 tidak ditemukan di daftar pekerjaan POSKO. Tarik untuk memuat ulang.')),
        );
        return;
      }
      await Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => DetailWoScreen(item: item, source: _workOrders),
      ));
      if (mounted) _load();
    } on Object catch (e) {
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(readErrorFrom(e).message)),
      );
    }
  }

  String _status(P0Summary item) => switch (item.workOrderStatus) {
    'DITUGASKAN' => 'Ditugaskan',
    'DIKERJAKAN' => 'Dikerjakan',
    'MENUNGGU_VERIFIKASI' => 'Menunggu verifikasi Admin',
    'SELESAI' => 'Terverifikasi selesai',
    'RESCHEDULE_DIAJUKAN' => 'Reschedule menunggu Admin',
    'DIJADWALKAN_ULANG' => 'Dijadwalkan ulang',
    _ => item.workOrderStatus,
  };

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: const SubpageAppBar(title: 'P0', subtitle: 'Pekerjaan POSKO dari sesi PASILA'),
    body: RefreshIndicator(
      onRefresh: _load,
      child: _loading && _items.isEmpty
          ? ListView(children: const [LoadingCard('Memuat P0...')])
          : _error != null
              ? ListView(padding: const EdgeInsets.all(16), children: [ErrorCard(message: _error!, onRetry: _load)])
              : _items.isEmpty
                  ? ListView(padding: const EdgeInsets.all(24), children: [
                      const SizedBox(height: 48),
                      const Icon(Icons.task_alt_outlined, size: 48, color: AppColors.textMuted),
                      const SizedBox(height: 12),
                      Text('Belum ada P0 yang ditugaskan', textAlign: TextAlign.center, style: AppText.title),
                      const SizedBox(height: 8),
                      Text('P0 hanya tampil setelah sah menjadi pekerjaan POSKO. Periksa kembali dengan menarik layar ke bawah.', textAlign: TextAlign.center, style: AppText.body),
                    ])
                  : ListView(padding: const EdgeInsets.all(16), children: [
                      Container(
                        padding: const EdgeInsets.all(12),
                        decoration: BoxDecoration(color: AppColors.primarySoft, borderRadius: BorderRadius.circular(12)),
                        child: const Text('P0 tidak termasuk kuota enam WO APKUK dan tidak dapat dilimpahkan.'),
                      ),
                      const SizedBox(height: 12),
                      for (final p0 in _items) Card(
                        child: InkWell(
                          borderRadius: BorderRadius.circular(12),
                          onTap: () => _open(p0),
                          child: Padding(
                            padding: const EdgeInsets.all(16),
                            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                              Row(children: [Expanded(child: Text(p0.code, style: AppText.title)), const Icon(Icons.chevron_right)]),
                              const SizedBox(height: 8),
                              Text(_status(p0), style: AppText.label.copyWith(color: AppColors.primary)),
                              const SizedBox(height: 10),
                              Text(p0.description, style: AppText.body),
                              const SizedBox(height: 8),
                              Text('Section ${p0.section} · ${p0.feeder}', style: AppText.caption),
                              Text('PASILA ${p0.sessionCode} · Shift ${p0.shiftCode ?? '—'}', style: AppText.caption),
                              if (p0.workDate != null) Text('Tanggal kerja ${p0.workDate}', style: AppText.caption),
                              const SizedBox(height: 10),
                              const Text('Buka detail, pelaksanaan, foto, GPS, personel, dan hasil verifikasi Admin.'),
                            ]),
                          ),
                        ),
                      ),
                    ]),
    ),
  );
}
