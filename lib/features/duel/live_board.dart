import 'dart:async';
import 'dart:math';

import 'package:flutter/material.dart';

import '../../core/design/design.dart';
import '../../core/duel_ui.dart' show PikoCoinIcon;
import 'home_portrait_widgets.dart' show pcText;

/// One row on the home live board.
class LiveLine {
  const LiveLine({
    required this.name,
    required this.won,
    required this.game,
    this.isDemo = false,
    this.demoCoins,
  });

  final String name;
  final bool won;
  final String game;
  final bool isDemo;
  final int? demoCoins;
}

const _firstNames = [
  'Rafiq',
  'Karim',
  'Jamal',
  'Sohel',
  'Imran',
  'Tanvir',
  'Sabbir',
  'Rakib',
  'Farhan',
  'Nayeem',
  'Shakil',
  'Habib',
  'Arif',
  'Mamun',
  'Rubel',
  'Shahin',
  'Nusrat',
  'Sumaiya',
  'Sharmin',
  'Sadia',
  'Mitu',
  'Anika',
  'Rupa',
  'Liza',
];

const _lastNames = [
  'Ahmed',
  'Hossain',
  'Islam',
  'Khan',
  'Rahman',
  'Akter',
  'Chowdhury',
  'Sarker',
];

const _games = ['Ludo', 'Pool', 'Carrom'];

String liveGameLabel(String raw) {
  switch (raw) {
    case 'ludo':
      return 'Ludo';
    case 'carrom':
      return 'Carrom';
    case 'poker':
      return 'Poker';
    case 'billiard':
    case 'pool':
    case 'eight':
    case 'nine':
    case 'ten':
      return 'Pool';
    default:
      return raw.isEmpty ? 'Pool' : raw;
  }
}

/// 100 lines. Real results from the last day stay as they are.
/// Demo names fill the rest so the split is 70 wins and 30 losses
/// when the real rows leave enough room.
List<LiveLine> buildLiveLines({
  required List<({String name, bool won, String game})> real,
  required int seed,
}) {
  final rng = Random(seed);
  final lines = <LiveLine>[];
  for (final row in real) {
    if (lines.length >= 40) break;
    final name = row.name.trim();
    if (name.isEmpty) continue;
    lines.add(
      LiveLine(name: name, won: row.won, game: liveGameLabel(row.game)),
    );
  }
  final names = <String>[
    for (final first in _firstNames)
      for (final last in _lastNames) '$first $last',
  ]..shuffle(rng);
  var nameAt = 0;
  var wins = lines.where((line) => line.won).length;
  while (lines.length < 100 && nameAt < names.length) {
    final name = names[nameAt++];
    if (lines.any((line) => line.name == name)) continue;
    final left = 100 - lines.length;
    final winsLeft = (70 - wins).clamp(0, left);
    final lossesLeft = left - winsLeft;
    final won =
        winsLeft > 0 &&
        (lossesLeft == 0 || rng.nextInt(winsLeft + lossesLeft) < winsLeft);
    if (won) wins++;
    lines.add(
      LiveLine(
        name: name,
        won: won,
        game: _games[rng.nextInt(3)],
        isDemo: true,
        demoCoins: [100, 250, 500, 1000, 2500, 5000][rng.nextInt(6)],
      ),
    );
  }
  return lines;
}

Color _gameColor(String game) {
  return switch (game) {
    'Ludo' => DesignColors.pcTilePink,
    'Carrom' => DesignColors.pcTileTeal,
    'Poker' => DesignColors.pcTileBlue,
    _ => DesignColors.pcTileOrange,
  };
}

/// Rotating match results under the game tiles.
class LiveBoard extends StatefulWidget {
  const LiveBoard({
    super.key,
    required this.width,
    required this.height,
    required this.title,
    required this.winLabel,
    required this.lossLabel,
    required this.demoLabel,
    this.real = const [],
  });

  final double width;
  final double height;
  final String title;
  final String winLabel;
  final String lossLabel;
  final String demoLabel;
  final List<({String name, bool won, String game})> real;

  @override
  State<LiveBoard> createState() => _LiveBoardState();
}

class _LiveBoardState extends State<LiveBoard> {
  static const _rowMs = 2800;

  late final Timer _rotation;
  late List<LiveLine> _lines;
  int _firstRow = 0;

  @override
  void initState() {
    super.initState();
    _lines = _make();
    _rotation = Timer.periodic(const Duration(milliseconds: _rowMs), (_) {
      if (TickerMode.of(context)) {
        setState(() => _firstRow = (_firstRow + 1) % _lines.length);
      }
    });
  }

  List<LiveLine> _make() {
    final now = DateTime.now().toUtc();
    final seed = now.year * 1000 + now.month * 40 + now.day;
    final lines = buildLiveLines(real: widget.real, seed: seed);
    return lines.isEmpty
        ? const [LiveLine(name: '—', won: true, game: 'Pool')]
        : lines;
  }

  @override
  void didUpdateWidget(LiveBoard oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.real != widget.real) _lines = _make();
  }

  @override
  void dispose() {
    _rotation.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      width: widget.width,
      height: widget.height,
      child: DecoratedBox(
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(22),
          gradient: const LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [
              DesignColors.pcTilePink,
              DesignColors.pcTileOrange,
              DesignColors.pcTileTeal,
            ],
          ),
          boxShadow: const [
            BoxShadow(
              color: Color(0x66000000),
              blurRadius: 16,
              offset: Offset(0, 8),
            ),
          ],
        ),
        child: Padding(
          padding: const EdgeInsets.all(3),
          child: DecoratedBox(
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(19),
              gradient: const LinearGradient(
                begin: Alignment.topCenter,
                end: Alignment.bottomCenter,
                colors: [Color(0xFF2A1860), Color(0xFF1A1248)],
              ),
            ),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(18, 12, 18, 10),
              child: Column(
                children: [
                  Row(
                    children: [
                      Container(
                        width: 16,
                        height: 16,
                        decoration: const BoxDecoration(
                          shape: BoxShape.circle,
                          color: Color(0xFF3DDC84),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Text(
                          widget.title,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: pcText(30, weight: FontWeight.w900),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  Expanded(
                    child: LayoutBuilder(
                      builder: (context, constraints) {
                        final rowCount = min(
                          _lines.length,
                          max(1, (constraints.maxHeight / 66).floor()),
                        );
                        return Column(
                          children: [
                            for (var index = 0; index < rowCount; index++)
                              Expanded(
                                child: _LiveRow(
                                  line:
                                      _lines[(_firstRow + index) %
                                          _lines.length],
                                  winLabel: widget.winLabel,
                                  lossLabel: widget.lossLabel,
                                  demoLabel: widget.demoLabel,
                                ),
                              ),
                          ],
                        );
                      },
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _LiveRow extends StatelessWidget {
  const _LiveRow({
    required this.line,
    required this.winLabel,
    required this.lossLabel,
    required this.demoLabel,
  });

  final LiveLine line;
  final String winLabel;
  final String lossLabel;
  final String demoLabel;

  @override
  Widget build(BuildContext context) {
    final gameColor = _gameColor(line.game);
    final status = line.won ? const Color(0xFF3DDC84) : const Color(0xFFFF6B6B);
    return Row(
      children: [
        Container(
          width: 8,
          height: 28,
          decoration: BoxDecoration(
            color: gameColor,
            borderRadius: BorderRadius.circular(4),
          ),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Text(
            line.name,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: pcText(28, weight: FontWeight.w800),
          ),
        ),
        if (line.isDemo) ...[
          const SizedBox(width: 8),
          Tooltip(
            message: demoLabel,
            child: SizedBox(
              width: 106,
              child: FittedBox(
                fit: BoxFit.scaleDown,
                alignment: Alignment.centerRight,
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    const PikoCoinIcon(size: 22),
                    const SizedBox(width: 5),
                    Text(
                      '${line.demoCoins ?? 100}',
                      style: pcText(
                        20,
                        color: const Color(0xFFFFD76A),
                        weight: FontWeight.w800,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ],
        const SizedBox(width: 8),
        SizedBox(
          width: 92,
          child: Text(
            line.game,
            textAlign: TextAlign.end,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: pcText(22, color: gameColor, weight: FontWeight.w800),
          ),
        ),
        const SizedBox(width: 10),
        Container(
          width: 92,
          height: 40,
          alignment: Alignment.center,
          padding: const EdgeInsets.symmetric(vertical: 4),
          decoration: BoxDecoration(
            color: status.withValues(alpha: 0.16),
            borderRadius: BorderRadius.circular(8),
            border: Border.all(color: status.withValues(alpha: 0.7)),
          ),
          child: Text(
            line.won ? winLabel : lossLabel,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: pcText(20, color: status, weight: FontWeight.w900),
          ),
        ),
      ],
    );
  }
}
