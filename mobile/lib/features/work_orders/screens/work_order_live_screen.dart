import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';

/// Pintu masuk modul Work Order untuk satu sesi (mis. dari Profil):
/// Daftar WO → Detail WO yang sama dengan tab Work Order, memakai
/// [AppServices.workOrdersFor] (token, cakupan tim, dan cache offline akun).
///
/// Sebelumnya layar uji baca-saja terpisah; kini tidak ada UI kedua.
class WorkOrderLiveScreen extends StatefulWidget {
  const WorkOrderLiveScreen({super.key, required this.session, this.source});

  final FieldSession session;

  /// Diisi palsu di tes; bawaan dari [AppScope].
  final WorkOrderSource? source;

  @override
  State<WorkOrderLiveScreen> createState() => _WorkOrderLiveScreenState();
}

class _WorkOrderLiveScreenState extends State<WorkOrderLiveScreen> {
  late final WorkOrderSource _source =
      widget.source ?? AppScope.of(context).workOrdersFor(widget.session);

  @override
  Widget build(BuildContext context) {
    final shift = CurrentShift.fromBootstrap(widget.session.bootstrap);
    return DaftarWoScreen(
      source: _source,
      title: 'Work Order',
      subtitle: shift == null
          ? widget.session.teamName
          : 'Shift ${shift.code} · ${shift.dateLabel}',
    );
  }
}
