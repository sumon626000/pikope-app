import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../l10n/strings.dart';
import '../online/session.dart';

final _pendingResults = <ModalRoute<dynamic>>{};

Future<void> continueAfterMatchNotice(
  BuildContext context,
  WidgetRef ref,
  VoidCallback proceed,
) async {
  final route = ModalRoute.of(context);
  if (route == null || !route.isCurrent || !_pendingResults.add(route)) return;
  try {
    final session = ref.read(sessionProvider);
    final api = ref.read(apiProvider);
    if (api != null && session.signedIn && !session.isGuest) {
      final t = ref.read(stringsProvider);
      Map<String, dynamic>? notice;
      try {
        final result = await api
            .post('/match-notice/claim', const {})
            .timeout(const Duration(seconds: 3));
        notice = result['notice'] as Map<String, dynamic>?;
      } catch (_) {
        // Notices are optional. A failed request must not block the result.
      }
      if (!context.mounted || !route.isCurrent) return;
      if (notice != null) {
        final image = notice['image'] as String?;
        await showDialog<void>(
          context: context,
          builder: (dialogContext) => Dialog(
            backgroundColor: const Color(0xFF27204B),
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(22),
              side: const BorderSide(color: Color(0xFF9975F7)),
            ),
            clipBehavior: Clip.antiAlias,
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 440),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  ColoredBox(
                    color: const Color(0xFF433178),
                    child: Padding(
                      padding: const EdgeInsets.only(left: 16, right: 4),
                      child: Row(
                        children: [
                          Expanded(
                            child: Text(
                              notice!['title'] as String,
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(
                                color: Colors.white,
                                fontSize: 20,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                          IconButton(
                            tooltip: t.close,
                            color: Colors.white,
                            onPressed: () => Navigator.of(dialogContext).pop(),
                            icon: const Icon(Icons.close_rounded),
                          ),
                        ],
                      ),
                    ),
                  ),
                  Flexible(
                    child: SingleChildScrollView(
                      padding: const EdgeInsets.all(14),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          if (image != null)
                            ClipRRect(
                              borderRadius: BorderRadius.circular(12),
                              child: Image.memory(
                                base64Decode(image),
                                fit: BoxFit.contain,
                                errorBuilder: (_, _, _) =>
                                    const SizedBox.shrink(),
                              ),
                            ),
                          if ((notice['body'] as String).isNotEmpty)
                            Padding(
                              padding: EdgeInsets.only(
                                top: image == null ? 0 : 12,
                              ),
                              child: Text(
                                notice['body'] as String,
                                style: const TextStyle(
                                  color: Colors.white,
                                  fontSize: 15,
                                ),
                              ),
                            ),
                        ],
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
        );
      }
    }
    if (context.mounted && route.isCurrent) proceed();
  } finally {
    _pendingResults.remove(route);
  }
}
