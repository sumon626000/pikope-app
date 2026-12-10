import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/design/design.dart';
import '../../core/duel_ui.dart';
import '../../core/env.dart';
import '../../data/api_client.dart';
import '../online/session.dart';
import 'duel_chrome.dart';
import 'home_portrait_widgets.dart' show pcText;
import '../../l10n/strings.dart';

/// The player's 6-digit ID. Friends enter this same number as a refer code.
class ReferScreen extends ConsumerStatefulWidget {
  const ReferScreen({super.key});

  @override
  ConsumerState<ReferScreen> createState() => _ReferScreenState();
}

class _ReferScreenState extends ConsumerState<ReferScreen> {
  final _friend = TextEditingController();
  Map<String, dynamic>? _info;
  String? _error;
  bool _applying = false;
  bool _copied = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _friend.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    if (!Env.hasBackend) {
      setState(() => _error = ref.read(stringsProvider).referNeedServer);
      return;
    }
    try {
      if (!await ref
          .read(sessionProvider.notifier)
          .tryRestoreExistingSession()) {
        if (mounted) {
          setState(() => _error = ref.read(stringsProvider).loginRequiredBody);
        }
        return;
      }
      final info = await ref.read(apiProvider)!.get('/referral');
      if (mounted) setState(() => _info = info);
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _error = ref.read(stringsProvider).maybeApi(e.message));
      }
    } catch (_) {
      if (mounted) {
        setState(() => _error = ref.read(stringsProvider).referLoadFail);
      }
    }
  }

  Future<void> _apply() async {
    final code = _friend.text.trim();
    if (!RegExp(r'^\d{6}$').hasMatch(code)) {
      setState(() => _error = ref.read(stringsProvider).referFriendId6);
      return;
    }
    setState(() {
      _applying = true;
      _error = null;
    });
    try {
      await ref.read(apiProvider)!.post('/referral/apply', {'code': code});
      final info = await ref.read(apiProvider)!.get('/referral');
      if (mounted) setState(() => _info = info);
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _error = ref.read(stringsProvider).maybeApi(e.message));
      }
    } finally {
      if (mounted) setState(() => _applying = false);
    }
  }

  void _copy(String id) {
    Clipboard.setData(ClipboardData(text: id));
    setState(() => _copied = true);
  }

  @override
  Widget build(BuildContext context) {
    final t = ref.watch(stringsProvider);
    final info = _info;
    final phone = DesignBreakpoints.phoneLike(context);

    if (info == null) {
      final loading = Center(
        child: _error == null
            ? const CircularProgressIndicator(color: DuelColors.silver)
            : Text(
                _error!,
                textAlign: TextAlign.center,
                style: pcText(18, color: DuelColors.red),
              ),
      );
      return DuelPage(title: t.referTitle, sub: t.referSub, child: loading);
    }

    final content = ReferScreenContent(
      info: info,
      t: t,
      phone: phone,
      friendController: _friend,
      applying: _applying,
      copied: _copied,
      error: _error,
      onCopy: _copy,
      onApply: _apply,
    );

    return DuelPage(
      title: t.referTitle,
      expanded: !phone,
      contentTop: phone ? null : 198,
      child: content,
    );
  }
}

/// Loaded refer UI (also used in layout tests with mock data).
@visibleForTesting
class ReferScreenContent extends StatelessWidget {
  const ReferScreenContent({
    super.key,
    required this.info,
    required this.t,
    required this.phone,
    required this.friendController,
    required this.applying,
    required this.copied,
    required this.error,
    required this.onCopy,
    required this.onApply,
  });

  final Map<String, dynamic> info;
  final AppStrings t;
  final bool phone;
  final TextEditingController friendController;
  final bool applying;
  final bool copied;
  final String? error;
  final void Function(String id) onCopy;
  final VoidCallback onApply;

  @override
  Widget build(BuildContext context) {
    final id = info['code'] as String?;
    final rawPeople = info['people'];
    final people = <Map<String, dynamic>>[
      if (rawPeople is List)
        for (final e in rawPeople)
          if (e is Map) Map<String, dynamic>.from(e),
    ];
    final roomy = phone;
    final gap = roomy ? 18.0 : 14.0;

    final top = Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      mainAxisSize: MainAxisSize.min,
      children: [
        _IdHeroCard(t: t, phone: phone, id: id, copied: copied, onCopy: onCopy),
        SizedBox(height: gap),
        _StatsGrid(info: info, t: t, phone: phone),
        SizedBox(height: gap),
        _EarnHint(t: t, phone: phone, percent: info['percent'] as int),
        if (info['referredBy'] == null) ...[
          SizedBox(height: gap),
          _FriendApplyPanel(
            t: t,
            phone: phone,
            controller: friendController,
            applying: applying,
            onApply: onApply,
          ),
        ],
        if (error != null)
          Padding(
            padding: EdgeInsets.only(top: phone ? 8 : 10),
            child: Text(
              error!,
              style: pcText(phone ? 26 : 14, color: DuelColors.red),
            ),
          ),
        SizedBox(height: gap),
        if (people.isNotEmpty)
          Text(
            t.referListHeader(people.length),
            style: pcText(
              roomy ? 32 : 15,
              color: DesignColors.pcTextDim,
              weight: FontWeight.w800,
            ),
          ),
      ],
    );

    if (phone) return _phoneScroll(top, people, t);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        top,
        if (people.isEmpty)
          Expanded(child: _EmptyReferPanel(t: t, phone: false))
        else ...[
          const SizedBox(height: 10),
          Expanded(child: _PeoplePanel(people: people, phone: false)),
        ],
      ],
    );
  }

  Widget _phoneScroll(
    Widget top,
    List<Map<String, dynamic>> people,
    AppStrings t,
  ) {
    return CustomScrollView(
      physics: const AlwaysScrollableScrollPhysics(),
      cacheExtent: 1200,
      slivers: [
        SliverToBoxAdapter(child: top),
        if (people.isEmpty)
          SliverFillRemaining(
            hasScrollBody: false,
            child: _EmptyReferPanel(t: t, phone: true, roomy: true),
          )
        else
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(0, 12, 0, 16),
            sliver: DecoratedSliver(
              decoration: BoxDecoration(
                color: DesignColors.pcPanelDeep,
                borderRadius: BorderRadius.circular(18),
                border: Border.all(color: const Color(0xFF8C7CE8), width: 2),
              ),
              sliver: SliverPadding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 6,
                ),
                sliver: SliverList.separated(
                  itemCount: people.length,
                  separatorBuilder: (_, _) => Divider(
                    height: 1,
                    color: DesignColors.pcPanelRim.withValues(alpha: 0.35),
                  ),
                  itemBuilder: (_, i) {
                    final row = people[i];
                    return _ReferPersonRow(
                      index: i + 1,
                      name: '${row['name']}',
                      earned: _earnedCoins(row['earned']),
                      phone: true,
                    );
                  },
                ),
              ),
            ),
          ),
      ],
    );
  }

  static int _earnedCoins(Object? raw) {
    if (raw is int) return raw;
    if (raw is num) return raw.round();
    if (raw is String) return int.tryParse(raw) ?? 0;
    return 0;
  }
}

class _IdHeroCard extends StatelessWidget {
  const _IdHeroCard({
    required this.t,
    required this.phone,
    required this.id,
    required this.copied,
    required this.onCopy,
  });

  final AppStrings t;
  final bool phone;
  final String? id;
  final bool copied;
  final void Function(String id) onCopy;

  @override
  Widget build(BuildContext context) {
    final roomy = phone;
    return Container(
      padding: EdgeInsets.fromLTRB(
        roomy ? 24 : 22,
        roomy ? 22 : 18,
        roomy ? 20 : 18,
        roomy ? 22 : 18,
      ),
      decoration: duelPanel(
        radius: phone ? 16 : 18,
        rim: DesignColors.pcGold.withValues(alpha: 0.55),
        rimWidth: 1.5,
      ),
      child: Row(
        children: [
          Container(
            width: roomy ? 88 : 56,
            height: roomy ? 88 : 56,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(phone ? 12 : 14),
              gradient: const LinearGradient(
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
                colors: [DesignColors.pcGold, DesignColors.pcGoldDeep],
              ),
              boxShadow: [
                BoxShadow(
                  color: DesignColors.pcGold.withValues(alpha: 0.35),
                  blurRadius: 14,
                ),
              ],
            ),
            child: Icon(
              Icons.card_giftcard_rounded,
              color: Colors.white,
              size: roomy ? 46 : 30,
            ),
          ),
          SizedBox(width: phone ? 12 : 16),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  t.playerId,
                  style: pcText(
                    roomy ? 28 : 13,
                    color: DesignColors.pcTextDim,
                    weight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 4),
                FittedBox(
                  fit: BoxFit.scaleDown,
                  alignment: Alignment.centerLeft,
                  child: Text(
                    id ?? '——————',
                    style: pcText(
                      roomy ? 96 : 40,
                      weight: FontWeight.w900,
                      color: DesignColors.pcText,
                    ),
                  ),
                ),
              ],
            ),
          ),
          SizedBox(width: phone ? 8 : 12),
          DuelButton(
            label: copied ? t.copied : t.copy,
            icon: copied ? Icons.check_rounded : Icons.copy_rounded,
            width: roomy ? 220 : 168,
            height: roomy ? 88 : 52,
            fontSize: roomy ? 30 : 17,
            color: copied ? DesignColors.pcCash : DesignColors.pcBlueButton,
            onPressed: id == null ? null : () => onCopy(id!),
          ),
        ],
      ),
    );
  }
}

class _EarnHint extends StatelessWidget {
  const _EarnHint({
    required this.t,
    required this.phone,
    required this.percent,
  });

  final AppStrings t;
  final bool phone;
  final int percent;

  @override
  Widget build(BuildContext context) {
    return Text(
      t.referFriendsEarnPct(percent),
      textAlign: TextAlign.center,
      style: pcText(
        phone ? 26 : 14,
        color: DesignColors.pcTextDim,
        weight: FontWeight.w600,
      ),
    );
  }
}

class _StatsGrid extends StatelessWidget {
  const _StatsGrid({required this.info, required this.t, required this.phone});

  final Map<String, dynamic> info;
  final AppStrings t;
  final bool phone;

  @override
  Widget build(BuildContext context) {
    final items = [
      (t.statInvited, '${info['invited']}', const Color(0xFF8FD0FF)),
      (t.statToday, '${info['earnedToday']}', DesignColors.pcCash),
      (t.statThisMonth, '${info['earnedMonth']}', DesignColors.pcGold),
      (t.statTotal, '${info['earned']}', const Color(0xFFB9A6FF)),
    ];

    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (final item in items)
          Expanded(
            child: _StatTile(
              label: item.$1,
              value: item.$2,
              accent: item.$3,
              phone: phone,
            ),
          ),
      ],
    );
  }
}

class _StatTile extends StatelessWidget {
  const _StatTile({
    required this.label,
    required this.value,
    required this.accent,
    required this.phone,
  });

  final String label;
  final String value;
  final Color accent;
  final bool phone;

  @override
  Widget build(BuildContext context) {
    final roomy = phone;
    return Container(
      margin: EdgeInsets.symmetric(horizontal: roomy ? 6 : 4),
      decoration: BoxDecoration(
        color: accent.withValues(alpha: 0.1),
        borderRadius: BorderRadius.circular(roomy ? 18 : 12),
        border: Border.all(
          color: accent.withValues(alpha: 0.5),
          width: roomy ? 2 : 1,
        ),
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        children: [
          Container(
            height: roomy ? 8 : 3,
            color: accent.withValues(alpha: 0.9),
          ),
          Padding(
            padding: EdgeInsets.fromLTRB(
              6,
              roomy ? 16 : 10,
              6,
              roomy ? 16 : 10,
            ),
            child: Column(
              children: [
                FittedBox(
                  fit: BoxFit.scaleDown,
                  child: Text(
                    value,
                    style: pcText(
                      roomy ? 48 : 22,
                      weight: FontWeight.w900,
                      color: accent,
                    ),
                  ),
                ),
                SizedBox(height: roomy ? 6 : 4),
                Text(
                  label,
                  textAlign: TextAlign.center,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: pcText(
                    roomy ? 22 : 12,
                    color: DesignColors.pcTextDim,
                    weight: FontWeight.w800,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _FriendApplyPanel extends StatelessWidget {
  const _FriendApplyPanel({
    required this.t,
    required this.phone,
    required this.controller,
    required this.applying,
    required this.onApply,
  });

  final AppStrings t;
  final bool phone;
  final TextEditingController controller;
  final bool applying;
  final VoidCallback onApply;

  @override
  Widget build(BuildContext context) {
    final roomy = phone;
    final widePhone =
        phone && !roomy && MediaQuery.sizeOf(context).width >= 480;
    final field = TextField(
      controller: controller,
      maxLength: 6,
      keyboardType: TextInputType.number,
      inputFormatters: [FilteringTextInputFormatter.digitsOnly],
      style: pcText(roomy ? 36 : 20, weight: FontWeight.w800),
      decoration: InputDecoration(
        hintText: t.friendIdOptional,
        counterText: '',
        isDense: phone && !roomy,
        contentPadding: EdgeInsets.symmetric(
          horizontal: roomy ? 20 : 16,
          vertical: roomy ? 22 : 16,
        ),
      ),
    );
    final btn = DuelButton(
      label: applying ? t.saving : t.useId,
      width: phone ? (widePhone ? 120 : double.infinity) : 180,
      height: roomy ? 96 : 52,
      fontSize: roomy ? 34 : 18,
      color: DesignColors.pcBlueButton,
      onPressed: applying ? null : onApply,
    );

    return Container(
      padding: EdgeInsets.all(roomy ? 22 : 16),
      decoration: duelPanel(radius: phone ? 18 : 16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (phone && !widePhone) ...[
            field,
            const SizedBox(height: 10),
            btn,
          ] else
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(child: field),
                SizedBox(width: phone ? 10 : 14),
                Padding(
                  padding: EdgeInsets.only(top: phone ? 2 : 4),
                  child: btn,
                ),
              ],
            ),
        ],
      ),
    );
  }
}

class _EmptyReferPanel extends StatelessWidget {
  const _EmptyReferPanel({
    required this.t,
    required this.phone,
    this.roomy = false,
  });

  final AppStrings t;
  final bool phone;
  final bool roomy;

  @override
  Widget build(BuildContext context) {
    final icon = roomy ? 128.0 : (phone ? 52.0 : 64.0);
    return Container(
      width: double.infinity,
      alignment: Alignment.center,
      padding: EdgeInsets.symmetric(
        horizontal: roomy ? 28 : (phone ? 16 : 24),
        vertical: roomy ? 28 : (phone ? 22 : 28),
      ),
      decoration: duelPanel(radius: phone ? 18 : 16),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            width: icon,
            height: icon,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              color: DesignColors.pcPanelLight.withValues(alpha: 0.35),
              border: Border.all(
                color: DesignColors.pcPanelRim.withValues(alpha: 0.7),
              ),
            ),
            child: Icon(
              Icons.people_outline_rounded,
              size: icon * 0.52,
              color: DesignColors.pcTextDim,
            ),
          ),
          SizedBox(height: roomy ? 20 : (phone ? 12 : 14)),
          Text(
            t.noFriendsReferYet,
            textAlign: TextAlign.center,
            style: pcText(
              roomy ? 36 : 16,
              color: DesignColors.pcTextDim,
              weight: FontWeight.w700,
            ),
          ),
        ],
      ),
    );
  }
}

class _PeoplePanel extends StatelessWidget {
  const _PeoplePanel({required this.people, required this.phone});

  final List<Map<String, dynamic>> people;
  final bool phone;

  static int _earnedCoins(Object? raw) {
    if (raw is int) return raw;
    if (raw is num) return raw.round();
    if (raw is String) return int.tryParse(raw) ?? 0;
    return 0;
  }

  @override
  Widget build(BuildContext context) {
    return Container(
      decoration: duelPanel(radius: phone ? 14 : 16),
      padding: EdgeInsets.symmetric(
        horizontal: phone ? 10 : 14,
        vertical: phone ? 4 : 6,
      ),
      child: ListView.separated(
        physics: const AlwaysScrollableScrollPhysics(),
        itemCount: people.length,
        separatorBuilder: (_, _) => Divider(
          height: 1,
          color: DesignColors.pcPanelRim.withValues(alpha: 0.35),
        ),
        itemBuilder: (_, i) => _ReferPersonRow(
          index: i + 1,
          name: '${people[i]['name']}',
          earned: _earnedCoins(people[i]['earned']),
          phone: phone,
        ),
      ),
    );
  }
}

class _ReferPersonRow extends StatelessWidget {
  const _ReferPersonRow({
    required this.index,
    required this.name,
    required this.earned,
    required this.phone,
  });

  final int index;
  final String name;
  final int earned;
  final bool phone;

  @override
  Widget build(BuildContext context) {
    final initial = name.trim().isEmpty ? '?' : name.trim()[0].toUpperCase();
    final avatar = phone ? 64.0 : 36.0;
    return Padding(
      padding: EdgeInsets.symmetric(vertical: phone ? 14 : 10),
      child: Row(
        children: [
          Container(
            width: avatar,
            height: avatar,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(10),
              gradient: const LinearGradient(
                colors: [DesignColors.pcPanelLight, DesignColors.pcPanelDeep],
              ),
              border: Border.all(
                color: DesignColors.pcPanelRim.withValues(alpha: 0.7),
              ),
            ),
            child: Text(
              initial,
              style: pcText(
                phone ? 28 : 15,
                weight: FontWeight.w900,
                color: DesignColors.pcGold,
              ),
            ),
          ),
          SizedBox(width: phone ? 10 : 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  name,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: pcText(phone ? 30 : 16, weight: FontWeight.w800),
                ),
                Text(
                  '#$index',
                  style: pcText(phone ? 22 : 11, color: DesignColors.pcTextDim),
                ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              PikoCoinIcon(size: phone ? 32 : 20),
              const SizedBox(width: 4),
              Text(
                formatCoins(earned, compact: earned >= 100000),
                style: pcText(
                  phone ? 28 : 15,
                  color: DesignColors.pcGold,
                  weight: FontWeight.w900,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}
