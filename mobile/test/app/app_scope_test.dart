import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/features/auth/data/posko_auth.dart';
import 'package:mobile/features/auth/screens/posko_session_screen.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';

import '../support/fake_posko_auth.dart';
import '../support/fake_work_orders.dart';

void main() {
  test('sesi bolak-balik lewat JSON tanpa kehilangan data', () {
    final session = fakeSession();
    final restored = PoskoSession.fromJson(session.toJson())!;

    expect(restored.token, session.token);
    expect(restored.teamName, 'POSKO JABUNG');
    expect(restored.personnelCount, 8);
    expect(PoskoSession.fromJson(null), isNull);
    expect(PoskoSession.fromJson({'token': 1}), isNull);
  });

  test('MemorySessionStore menyimpan dan menghapus sesi', () async {
    final store = MemorySessionStore();
    expect(await store.read(), isNull);

    await store.save({'token': 'x'});
    expect(await store.read(), {'token': 'x'});

    await store.clear();
    expect(await store.read(), isNull);
  });

  testWidgets('layanan dari AppScope dipakai layar: login menyimpan sesi, '
      'Beranda memakai repository terpasang, logout menghapus sesi', (
    tester,
  ) async {
    final sessions = MemorySessionStore();
    String? tokenUsed;
    final services = AppServices(
      auth: FakePoskoAuth(),
      sessions: sessions,
      workOrdersFor: (session) {
        tokenUsed = session.token;
        return FakeWorkOrderSource();
      },
    );

    await tester.pumpWidget(UlpSribhawonoApp(services: services));
    await tester.pumpAndSettle(); // tunggu pemulihan sesi selesai
    await tester.enterText(find.byType(TextFormField).at(0), 'POSKO_UJI');
    await tester.enterText(find.byType(TextFormField).at(1), 'rahasia-tes');
    await tester.tap(find.text('Masuk'));
    await tester.pumpAndSettle();

    expect(find.byType(BerandaScreen), findsOneWidget);
    expect(tokenUsed, 'fake-token-never-used-on-network');
    expect(find.text('Tiang JP-045'), findsOneWidget);
    expect((await sessions.read())?['account']['username'], 'POSKO_UJI');

    await tester.tap(find.text('Profil'));
    await tester.pumpAndSettle();
    expect(find.byType(PoskoSessionScreen), findsOneWidget);

    await tester.scrollUntilVisible(find.text('Logout dari server'), 200);
    await tester.tap(find.text('Logout dari server'));
    await tester.pumpAndSettle();
    expect(await sessions.read(), isNull);
  });
}
