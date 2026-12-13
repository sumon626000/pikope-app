import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/app_state.dart';
import '../duel/lobby_data.dart';
import '../online/session.dart';
import 'login_screen.dart';

/// True when the player linked a mobile login (not a guest session).
bool hasRegisteredAccount(WidgetRef ref) {
  final session = ref.read(sessionProvider);
  return session.signedIn && !session.isGuest;
}

/// Header wallet when registered; null while browsing without an account.
int? lobbyDisplayCoins(WidgetRef ref) {
  if (!hasRegisteredAccount(ref)) return null;
  return ref.watch(sessionProvider).walletCoins;
}

bool _authPageOpen = false;

/// Waits for a saved token to hydrate session (fast Shop/+ tap right after splash).
Future<bool> _restoreRegisteredIfSaved(WidgetRef ref) async {
  if (hasRegisteredAccount(ref)) return true;
  if (ref.read(settingsProvider).authToken.isEmpty) return false;
  final notifier = ref.read(sessionProvider.notifier);
  for (var attempt = 0; attempt < 4; attempt++) {
    try {
      if (await notifier.tryRestoreExistingSession() &&
          hasRegisteredAccount(ref)) {
        return true;
      }
    } catch (_) {}
    if (attempt < 3) {
      await Future<void>.delayed(Duration(milliseconds: 250 * (attempt + 1)));
    }
  }
  return hasRegisteredAccount(ref);
}

Future<bool> _openSignUp(BuildContext context) async {
  if (_authPageOpen) return false;
  _authPageOpen = true;
  try {
    final authenticated = await Navigator.of(context).push<bool>(
      PageRouteBuilder<bool>(
        opaque: false,
        barrierColor: Colors.transparent,
        pageBuilder: (_, _, _) =>
            const LoginScreen(popOnSuccess: true, startInSignUp: true),
        transitionsBuilder: (_, animation, _, child) => FadeTransition(
          opacity: CurvedAnimation(parent: animation, curve: Curves.easeOut),
          child: child,
        ),
      ),
    );
    return authenticated == true;
  } finally {
    _authPageOpen = false;
  }
}

/// Ask for sign-up / login when a feature needs a saved account. Returns true if registered.
Future<bool> requireRegisteredAccount(
  BuildContext context,
  WidgetRef ref,
) async {
  if (await _restoreRegisteredIfSaved(ref)) return true;
  if (!context.mounted) return false;
  final ok = await _openSignUp(context);
  if (!context.mounted) return false;
  if (ok && hasRegisteredAccount(ref)) {
    ref.read(lobbyProvider.notifier).refresh();
    return true;
  }
  return false;
}
