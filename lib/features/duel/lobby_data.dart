import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/env.dart';
import '../../core/push_service.dart';
import '../../data/api_client.dart';
import '../online/session.dart';

/// The two staked modes of the lobby.
enum DuelMode { billiard, eight, nine, ten, poker, ludo2, ludo4, carrom }

extension DuelModeInfo on DuelMode {
  String get apiName => name;
  String get title => switch (this) {
    DuelMode.billiard => 'BILLIARD',
    DuelMode.eight => '8-BALL',
    DuelMode.nine => '9-BALL',
    DuelMode.ten => '10-BALL',
    DuelMode.poker => 'BILLIARD POKER',
    DuelMode.ludo2 || DuelMode.ludo4 => 'LUDO',
    DuelMode.carrom => 'CARROM',
  };
  int get seats => this == DuelMode.poker || this == DuelMode.ludo4 ? 4 : 2;

  /// The server lobby only lists 'billiard' and 'poker' stakes; Ludo and
  /// carrom reuse the billiard ladder (prize scales with the seat count instead).
  String get stakeKey => this == DuelMode.poker ? 'poker' : 'billiard';
  bool get isPoker => this == DuelMode.poker;
}

/// API game key from a waiting room or challenge payload.
DuelMode? duelModeFromApi(String game) => switch (game) {
  'poker' => DuelMode.poker,
  'eight' => DuelMode.eight,
  'nine' => DuelMode.nine,
  'ten' => DuelMode.ten,
  'billiard' => DuelMode.billiard,
  'ludo2' => DuelMode.ludo2,
  'ludo4' => DuelMode.ludo4,
  'carrom' => DuelMode.carrom,
  _ => null,
};

int _asInt(Object? value, [int fallback = 0]) {
  if (value is int) return value;
  if (value is num) return value.round();
  if (value is String)
    return int.tryParse(value) ?? double.tryParse(value)?.round() ?? fallback;
  return fallback;
}

class BetLevel {
  const BetLevel({
    required this.level,
    required this.name,
    required this.stake,
    required this.fee,
    required this.buyIn,
    required this.players,
    this.prize,
    this.minPrize,
    this.maxPrize,
  });

  final int level;
  final String name;
  final int stake;
  final int fee;
  final int buyIn;
  final int players;

  String get displayName => name.isNotEmpty ? name : '$stake';

  /// Billiard: what the winner takes.
  final int? prize;

  /// Billiard Poker: the smallest and the largest prize the jackpot can draw.
  final int? minPrize;
  final int? maxPrize;

  factory BetLevel.fromJson(Map<String, dynamic> j) => BetLevel(
    level: _asInt(j['level']),
    name: (j['name'] as String?)?.trim() ?? '',
    stake: _asInt(j['stake']),
    fee: _asInt(j['fee']),
    buyIn: _asInt(j['buyIn']),
    players: _asInt(j['players']),
    prize: j['prize'] == null ? null : _asInt(j['prize']),
    minPrize: j['minPrize'] == null ? null : _asInt(j['minPrize']),
    maxPrize: j['maxPrize'] == null ? null : _asInt(j['maxPrize']),
  );
}

class CoinShopPack {
  const CoinShopPack({
    required this.id,
    required this.name,
    required this.coins,
    required this.discountPercent,
    required this.globalDiscountPercent,
    required this.receiveCoins,
    required this.priceCoins,
    required this.free,
    required this.claimed,
  });

  final String id;
  final String name;
  final int coins;
  final int discountPercent;
  final int globalDiscountPercent;
  final int receiveCoins;
  final int priceCoins;
  final bool free;
  final bool claimed;

  /// Pico coin credited on BDT deposit (base + bonus %), e.g. 100 @ 5% → 105.
  int get depositReceiveCoins {
    if (receiveCoins > coins) return receiveCoins;
    if (discountPercent > 0) return coins + (coins * discountPercent ~/ 100);
    return receiveCoins > 0 ? receiveCoins : coins;
  }

  factory CoinShopPack.fromJson(Map<String, dynamic> j) {
    final coins = _asInt(j['coins']);
    final discount = _asInt(j['discountPercent']);
    final fromApi = _asInt(j['receiveCoins']);
    final withBonus = discount > 0 ? coins + (coins * discount ~/ 100) : coins;
    final receive = fromApi >= withBonus ? fromApi : withBonus;
    return CoinShopPack(
      id: j['id'] as String,
      name: j['name'] as String,
      coins: coins,
      discountPercent: discount,
      globalDiscountPercent: _asInt(j['globalDiscountPercent']),
      receiveCoins: receive,
      priceCoins: _asInt(j['priceCoins']),
      free: j['free'] as bool? ?? false,
      claimed: j['claimed'] as bool? ?? false,
    );
  }
}

class CoinDepositConfig {
  const CoinDepositConfig({
    required this.enabled,
    required this.manualEnabled,
    required this.autoEnabled,
    this.chaoPaoEnabled = false,
    this.localPaymentMethods = const [101, 102],
    this.cryptoEnabled = false,
    required this.minBdt,
    required this.maxBdt,
    required this.coinPerBdt,
    this.bdtPerUsd = 125,
    this.coinsPerUsd = 125,
    this.usdRateSource = 'fallback',
    required this.maxPendingPerUser,
    required this.paymentType,
    required this.agents,
  });

  final bool enabled;
  final bool manualEnabled;
  final bool autoEnabled;
  final bool chaoPaoEnabled;
  final List<int> localPaymentMethods;
  final bool cryptoEnabled;
  final int minBdt;
  final int maxBdt;
  final int coinPerBdt;
  final double bdtPerUsd;
  final int coinsPerUsd;
  final String usdRateSource;
  final int maxPendingPerUser;
  final String paymentType;
  final List<({String id, String label, String number})> agents;

  factory CoinDepositConfig.fromJson(Map<String, dynamic> j) {
    final coinPerBdt = j['coinPerBdt'] as int? ?? 1;
    final bdtPerUsd = (j['bdtPerUsd'] as num?)?.toDouble() ?? 125.0;
    final coinsPerUsd =
        j['coinsPerUsd'] as int? ??
        (bdtPerUsd * coinPerBdt).round().clamp(1, 1000000);
    return CoinDepositConfig(
      enabled: j['enabled'] as bool? ?? false,
      manualEnabled:
          j['manualEnabled'] as bool? ?? j['enabled'] as bool? ?? false,
      autoEnabled: j['autoEnabled'] as bool? ?? false,
      chaoPaoEnabled: j['chaoPaoEnabled'] as bool? ?? false,
      localPaymentMethods:
          (j['localPaymentMethods'] as List? ?? const [101, 102])
              .whereType<int>()
              .where((method) => method == 101 || method == 102)
              .toList(),
      cryptoEnabled: j['cryptoEnabled'] as bool? ?? false,
      minBdt: j['minBdt'] as int? ?? 100,
      maxBdt: j['maxBdt'] as int? ?? 50000,
      coinPerBdt: coinPerBdt,
      bdtPerUsd: bdtPerUsd,
      coinsPerUsd: coinsPerUsd,
      usdRateSource: j['usdRateSource'] as String? ?? 'fallback',
      maxPendingPerUser: j['maxPendingPerUser'] as int? ?? 3,
      paymentType: j['paymentType'] as String? ?? 'personal',
      agents: [
        for (final a
            in (j['agents'] as List? ?? const []).cast<Map<String, dynamic>>())
          (
            id: a['id'] as String,
            label: a['label'] as String,
            number: a['number'] as String,
          ),
      ],
    );
  }
}

class CoinTransferConfig {
  const CoinTransferConfig({
    required this.enabled,
    required this.feePercent,
    required this.minCoins,
    required this.maxCoins,
  });

  final bool enabled;
  final int feePercent;
  final int minCoins;
  final int maxCoins;

  factory CoinTransferConfig.fromJson(Map<String, dynamic> j) =>
      CoinTransferConfig(
        enabled: j['enabled'] as bool? ?? false,
        feePercent: j['feePercent'] as int? ?? 10,
        minCoins: j['minCoins'] as int? ?? 50,
        maxCoins: j['maxCoins'] as int? ?? 500000,
      );
}

class RedeemConfig {
  const RedeemConfig({
    required this.enabled,
    required this.minCoins,
    required this.maxCoins,
    required this.maxPendingPerUser,
    required this.coinPerBdt,
    required this.providers,
    this.pageText = const {},
    this.autoPayoutEnabled = false,
    this.autoPayoutLimit = 1000,
  });

  final Map<String, dynamic> pageText;
  final bool autoPayoutEnabled;
  final int autoPayoutLimit;
  final bool enabled;
  final int minCoins;
  final int maxCoins;
  final int maxPendingPerUser;
  final int coinPerBdt;
  final List<({String id, String label})> providers;

  factory RedeemConfig.fromJson(Map<String, dynamic> j) {
    const coinPerBdt = 1;
    return RedeemConfig(
      enabled: j['enabled'] as bool? ?? false,
      minCoins: j['minCoins'] as int? ?? 300,
      maxCoins: j['maxCoins'] as int? ?? 200000,
      maxPendingPerUser: j['maxPendingPerUser'] as int? ?? 2,
      coinPerBdt: coinPerBdt,
      pageText: Map<String, dynamic>.from(j['pageText'] as Map? ?? const {}),
      autoPayoutEnabled: j['autoPayoutEnabled'] as bool? ?? false,
      autoPayoutLimit: (j['autoPayoutLimit'] as num?)?.toInt() ?? 1000,
      providers: [
        for (final p
            in (j['providers'] as List? ?? const [])
                .cast<Map<String, dynamic>>())
          (id: p['id'] as String, label: p['label'] as String),
      ],
    );
  }
}

class CoinShopInfo {
  const CoinShopInfo({
    required this.globalDiscountPercent,
    required this.packs,
  });

  final int globalDiscountPercent;
  final List<CoinShopPack> packs;

  factory CoinShopInfo.fromJson(Map<String, dynamic> j) => CoinShopInfo(
    globalDiscountPercent: j['globalDiscountPercent'] as int? ?? 0,
    packs: [
      for (final p
          in (j['packs'] as List? ?? const []).cast<Map<String, dynamic>>())
        CoinShopPack.fromJson(p),
    ],
  );
}

class CueOffer {
  const CueOffer({
    required this.id,
    required this.name,
    required this.price,
    required this.currency,
    required this.owned,
  });

  final String id;
  final String name;
  final int price;
  final String currency;
  final bool owned;

  factory CueOffer.fromJson(Map<String, dynamic> j) => CueOffer(
    id: j['id'] as String,
    name: j['name'] as String,
    price: j['price'] as int,
    currency: j['currency'] as String,
    owned: j['owned'] as bool,
  );
}

class CoinTutorialVideos {
  const CoinTutorialVideos({
    required this.deposit,
    required this.redeem,
    required this.transfer,
  });

  final String deposit;
  final String redeem;
  final String transfer;

  factory CoinTutorialVideos.fromJson(Map<String, dynamic>? j) =>
      CoinTutorialVideos(
        deposit: j?['deposit'] as String? ?? '',
        redeem: j?['redeem'] as String? ?? '',
        transfer: j?['transfer'] as String? ?? '',
      );
}

class PushConfig {
  const PushConfig({
    required this.enabled,
    required this.channelId,
    required this.channelName,
  });

  final bool enabled;
  final String channelId;
  final String channelName;

  factory PushConfig.fromJson(Map<String, dynamic>? j) => PushConfig(
    enabled: j?['enabled'] as bool? ?? false,
    channelId: j?['channelId'] as String? ?? 'pikope_default',
    channelName: j?['channelName'] as String? ?? 'PikoPe',
  );
}

class DailyBonus {
  const DailyBonus({
    required this.available,
    required this.day,
    required this.rewards,
    required this.secondsToNext,
  });

  final bool available;

  /// Step of the ladder that can be claimed now (or was claimed today).
  final int day;
  final List<({int coins, int gems})> rewards;
  final int secondsToNext;

  factory DailyBonus.fromJson(Map<String, dynamic> j) => DailyBonus(
    available: j['available'] as bool,
    day: j['day'] as int,
    rewards: [
      for (final r in (j['rewards'] as List).cast<Map<String, dynamic>>())
        (coins: r['coins'] as int, gems: r['gems'] as int),
    ],
    secondsToNext: j['secondsToNext'] as int,
  );
}

class LobbyData {
  const LobbyData({
    required this.levels,
    required this.online,
    required this.jackpot,
    required this.daily,
    required this.cues,
    required this.boardPrices,
    required this.coinShop,
    required this.redeem,
    required this.coinDeposit,
    required this.coinTransfer,
    required this.coinTutorials,
    required this.push,
    required this.fetchedAt,
    this.dailyBonusEnabled = false,
    this.liveBoard = const [],
  });

  final Map<String, List<BetLevel>> levels;

  List<BetLevel> levelsFor(DuelMode mode) => levels[mode.stakeKey] ?? const [];
  final int online;
  final List<int> jackpot;
  final DailyBonus daily;
  final List<CueOffer> cues;
  final Map<String, Map<String, int>> boardPrices;
  final CoinShopInfo coinShop;
  final RedeemConfig redeem;
  final CoinDepositConfig coinDeposit;
  final CoinTransferConfig coinTransfer;
  final CoinTutorialVideos coinTutorials;
  final PushConfig push;
  final DateTime fetchedAt;

  /// Admin switch. Off (the default) hides the claim ladder.
  final bool dailyBonusEnabled;

  /// Real win/loss rows from the last 24 hours. The live board fills the rest.
  final List<({String name, bool won, String game})> liveBoard;

  static Map<String, Map<String, int>> _boardPricesFromJson(Object? raw) {
    if (raw is! Map) return const {};
    final out = <String, Map<String, int>>{};
    for (final entry in raw.entries) {
      if (entry.value is! Map) continue;
      out[entry.key.toString()] = {
        for (final p in (entry.value as Map).entries)
          p.key.toString(): (p.value as num).toInt(),
      };
    }
    return out;
  }

  /// Stake ladder for browsing before sign-in (matches server economy defaults).
  static LobbyData browsePreview() {
    const stakes = [25, 50, 100, 300, 500, 1000, 5000, 10000];
    const names = [
      'ROOKIE',
      'BRONZE',
      'SILVER',
      'GOLD',
      'PLATINUM',
      'DIAMOND',
      'ROYAL',
      'LEGEND',
    ];
    const rakePercent = 10;
    const winPayoutPercent = 180;

    int stakeFor(int entry) => (entry * 100 / (100 + rakePercent)).round();

    List<BetLevel> ladder({required bool poker}) {
      return [
        for (var i = 0; i < stakes.length; i++)
          (() {
            final stake = stakeFor(stakes[i]);
            final fee = stakes[i] - stake;
            return BetLevel(
              level: i + 1,
              name: names[i],
              stake: stake,
              fee: fee,
              buyIn: stakes[i],
              players: poker ? 4 : 2,
              prize: poker ? null : stake * 2 * winPayoutPercent ~/ 200,
              minPrize: poker ? stake * 3 : null,
              maxPrize: poker ? stake * 10000 : null,
            );
          })(),
      ];
    }

    return LobbyData(
      levels: {'billiard': ladder(poker: false), 'poker': ladder(poker: true)},
      online: 0,
      jackpot: const [3, 4, 8, 12, 100, 1000, 2500, 10000],
      daily: const DailyBonus(
        available: false,
        day: 0,
        rewards: [],
        secondsToNext: 86400,
      ),
      cues: const [],
      boardPrices: const {},
      coinShop: const CoinShopInfo(globalDiscountPercent: 0, packs: []),
      redeem: const RedeemConfig(
        enabled: false,
        minCoins: 0,
        maxCoins: 0,
        maxPendingPerUser: 0,
        coinPerBdt: 1,
        providers: [],
      ),
      coinDeposit: const CoinDepositConfig(
        enabled: false,
        manualEnabled: false,
        autoEnabled: false,
        cryptoEnabled: false,
        minBdt: 0,
        maxBdt: 0,
        coinPerBdt: 1,
        maxPendingPerUser: 0,
        paymentType: 'personal',
        agents: [],
      ),
      coinTransfer: const CoinTransferConfig(
        enabled: false,
        feePercent: 0,
        minCoins: 0,
        maxCoins: 0,
      ),
      coinTutorials: const CoinTutorialVideos(
        deposit: '',
        redeem: '',
        transfer: '',
      ),
      push: const PushConfig(
        enabled: false,
        channelId: 'pikope_default',
        channelName: 'PikoPe',
      ),
      fetchedAt: DateTime.now(),
    );
  }

  factory LobbyData.fromJson(Map<String, dynamic> j) => LobbyData(
    levels: {
      for (final key in const ['billiard', 'poker'])
        key: [
          for (final l
              in ((j['levels'] as Map<String, dynamic>)[key] as List)
                  .cast<Map<String, dynamic>>())
            BetLevel.fromJson(l),
        ],
    },
    online: j['online'] as int,
    jackpot: (j['jackpot'] as List).cast<int>(),
    daily: DailyBonus.fromJson(j['daily'] as Map<String, dynamic>),
    dailyBonusEnabled: j['dailyBonusEnabled'] as bool? ?? false,
    liveBoard: [
      for (final raw in (j['liveBoard'] as List?) ?? const [])
        if (raw is Map)
          (
            name: (raw['name'] ?? '').toString(),
            won: raw['won'] == true || raw['won'] == 1,
            game: (raw['game'] ?? '').toString(),
          ),
    ],
    cues: [
      for (final c in (j['cues'] as List).cast<Map<String, dynamic>>())
        CueOffer.fromJson(c),
    ],
    boardPrices: _boardPricesFromJson(j['boardPrices']),
    coinShop: CoinShopInfo.fromJson(
      j['coinShop'] as Map<String, dynamic>? ??
          const {'globalDiscountPercent': 0, 'packs': []},
    ),
    redeem: RedeemConfig.fromJson(
      j['redeem'] as Map<String, dynamic>? ?? const {'enabled': false},
    ),
    coinDeposit: CoinDepositConfig.fromJson(
      j['coinDeposit'] as Map<String, dynamic>? ?? const {'enabled': false},
    ),
    coinTransfer: CoinTransferConfig.fromJson(
      j['coinTransfer'] as Map<String, dynamic>? ?? const {'enabled': false},
    ),
    coinTutorials: CoinTutorialVideos.fromJson(
      j['coinTutorials'] as Map<String, dynamic>?,
    ),
    push: PushConfig.fromJson(j['push'] as Map<String, dynamic>?),
    fetchedAt: DateTime.now(),
  );
}

/// Wallet, bet levels, daily bonus and the cue shop, as the server has them.
class LobbyNotifier extends AsyncNotifier<LobbyData> {
  ApiClient get _api => ref.read(apiProvider)!;
  SessionNotifier get _session => ref.read(sessionProvider.notifier);

  @override
  Future<LobbyData> build() => _fetch();

  Future<LobbyData> _fetch() async {
    if (!Env.hasBackend) {
      throw ApiException(0, 'offline', 'This build has no game server.');
    }
    await _session.tryRestoreExistingSession();
    final user = ref.read(sessionProvider);
    if (!user.signedIn || user.isGuest) {
      return LobbyData.browsePreview();
    }
    final j = await _api.get('/lobby');
    _session.adopt(j['user'] as Map<String, dynamic>);
    final lobby = LobbyData.fromJson(j);
    if (lobby.push.enabled) {
      await PushService.configure(
        api: _api,
        enabled: true,
        channelId: lobby.push.channelId,
        channelName: lobby.push.channelName,
      );
    }
    return lobby;
  }

  /// Reloads quietly: the screens keep showing what they have meanwhile.
  Future<void> refresh() async {
    try {
      state = AsyncData(await _fetch());
    } on ApiException {
      // Keep the last good data; the next refresh tries again.
    }
  }

  /// Reload for flows that need lobby stakes now (e.g. send challenge). Propagates errors.
  Future<void> refreshRequired() async {
    state = const AsyncLoading();
    try {
      state = AsyncData(await _fetch());
    } catch (e, st) {
      state = AsyncError(e, st);
      rethrow;
    }
  }

  Future<({int coins, int gems})> claimDaily() async {
    final j = await _api.post('/daily/claim');
    _session.adopt(j['user'] as Map<String, dynamic>);
    final reward = j['reward'] as Map<String, dynamic>;
    await refresh();
    return (coins: reward['coins'] as int, gems: reward['gems'] as int);
  }

  Future<void> buyCue(String id) async {
    _session.adopt(
      (await _api.post('/cues/buy', {'id': id}))['user']
          as Map<String, dynamic>,
    );
    await refresh();
  }

  Future<void> equipCue(String id) async {
    _session.adopt(
      (await _api.post('/me/cue', {'id': id}))['user'] as Map<String, dynamic>,
    );
  }

  Future<int> buyCoinPack(String id) async {
    final j = await _api.post('/shop/coins/buy', {'id': id});
    _session.adopt(j['user'] as Map<String, dynamic>);
    await refresh();
    return j['receiveCoins'] as int;
  }
}

final lobbyProvider = AsyncNotifierProvider<LobbyNotifier, LobbyData>(
  LobbyNotifier.new,
);
