import 'package:billiard_poker/features/duel/live_board.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('demo board is 100 lines and 70 wins', () {
    final lines = buildLiveLines(real: const [], seed: 7);
    expect(lines, hasLength(100));
    expect(lines.where((line) => line.won).length, 70);
    expect(lines.map((line) => line.name).toSet(), hasLength(100));
    expect(lines.every((line) => line.isDemo), isTrue);
  });

  test('real results stay and the rest fills toward 70 wins', () {
    final real = [
      for (var i = 0; i < 10; i++) (name: 'Real $i', won: i < 8, game: 'ludo'),
    ];
    final lines = buildLiveLines(real: real, seed: 3);
    expect(lines, hasLength(100));
    expect(lines.take(10).map((line) => line.name).toList(), [
      for (var i = 0; i < 10; i++) 'Real $i',
    ]);
    expect(lines.take(10).where((line) => line.won).length, 8);
    expect(lines.take(10).any((line) => line.isDemo), isFalse);
    expect(lines.skip(10).every((line) => line.isDemo), isTrue);
    expect(lines.where((line) => line.won).length, 70);
  });

  testWidgets('live board paints two rows without overflow', (tester) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(
          body: Center(
            child: LiveBoard(
              width: 748,
              height: 230,
              title: 'LIVE',
              winLabel: 'WIN',
              lossLabel: 'LOSS',
              demoLabel: 'DEMO',
            ),
          ),
        ),
      ),
    );
    final demoLabels = find.byType(Tooltip);
    expect(demoLabels, findsNWidgets(2));
    final originalPosition = tester.getTopLeft(demoLabels.first);
    await tester.pump(const Duration(seconds: 3));
    expect(tester.takeException(), isNull);
    expect(find.text('LIVE'), findsOneWidget);
    expect(demoLabels, findsNWidgets(2));
    expect(tester.getTopLeft(demoLabels.first), originalPosition);
    final board = tester.getRect(find.byType(LiveBoard));
    expect(tester.getBottomRight(demoLabels.last).dy, lessThan(board.bottom));
  });
}
