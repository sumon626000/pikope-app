import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/app_theme.dart';
import '../../core/duel_ui.dart';
import '../../l10n/strings.dart';

/// Lifetime + today match stats for profile / settings.
class ProfileMatchStatsPanel extends ConsumerWidget {
  const ProfileMatchStatsPanel({
    super.key,
    required this.totalGames,
    required this.totalWins,
    required this.totalLosses,
    required this.winRate,
    required this.todayPlayed,
    required this.todayWins,
    required this.todayLosses,
    this.loading = false,
    this.compactHeader = false,
  });

  final int totalGames;
  final int totalWins;
  final int totalLosses;
  final int winRate;
  final int todayPlayed;
  final int todayWins;
  final int todayLosses;
  final bool loading;
  final bool compactHeader;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final t = ref.watch(stringsProvider);
    if (loading) {
      return const SizedBox(
        height: 64,
        child: Center(
          child: CircularProgressIndicator(
            color: DuelColors.gold,
            strokeWidth: 2.5,
          ),
        ),
      );
    }
    final gap = compactHeader ? 8.0 : 12.0;
    final stats = <({String label, String value, Color color})>[
      (
        label: t.statMatches,
        value: formatCoins(totalGames),
        color: Colors.white,
      ),
      (
        label: t.statWins,
        value: formatCoins(totalWins),
        color: DuelColors.green,
      ),
      (
        label: t.statLosses,
        value: formatCoins(totalLosses),
        color: DuelColors.red,
      ),
      (label: t.statWinRate, value: '$winRate%', color: DuelColors.gold),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            for (var i = 0; i < stats.length; i++) ...[
              if (i > 0)
                Container(
                  width: 1,
                  height: 32,
                  color: DuelColors.rimLight.withValues(alpha: 0.28),
                ),
              Expanded(
                child: Column(
                  children: [
                    Text(
                      stats[i].value,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: AppText.label(
                        18,
                        color: stats[i].color,
                        weight: FontWeight.w900,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      stats[i].label,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      textAlign: TextAlign.center,
                      style: AppText.label(
                        10,
                        color: DuelColors.dim,
                        weight: FontWeight.w800,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ],
        ),
        SizedBox(height: gap),
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            _TodayRoom(
              label: t.statTodayPlayed,
              value: '$todayPlayed',
              color: const Color(0xFF8FD0FF),
            ),
            _TodayRoom(
              label: t.statTodayWins,
              value: '$todayWins',
              color: DuelColors.green,
            ),
            _TodayRoom(
              label: t.statTodayLosses,
              value: '$todayLosses',
              color: DuelColors.red,
            ),
          ],
        ),
      ],
    );
  }
}

class _TodayRoom extends StatelessWidget {
  const _TodayRoom({
    required this.label,
    required this.value,
    required this.color,
  });

  final String label;
  final String value;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Expanded(
      child: Container(
        margin: const EdgeInsets.symmetric(horizontal: 3),
        decoration: BoxDecoration(
          color: color.withValues(alpha: 0.1),
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: color.withValues(alpha: 0.45)),
        ),
        clipBehavior: Clip.antiAlias,
        child: Column(
          children: [
            Container(height: 3, color: color.withValues(alpha: 0.9)),
            Padding(
              padding: const EdgeInsets.fromLTRB(4, 8, 4, 8),
              child: Column(
                children: [
                  Text(
                    value,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: AppText.label(
                      20,
                      color: color,
                      weight: FontWeight.w900,
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    label,
                    textAlign: TextAlign.center,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: AppText.label(
                      10,
                      color: DuelColors.dim,
                      weight: FontWeight.w800,
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}
