import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

/// Stable Android app/device identifier; browser storage identifier on web.
Future<String?> bonusDeviceKey() async {
  try {
    if (!kIsWeb && defaultTargetPlatform == TargetPlatform.android) {
      final id = await const MethodChannel(
        'pikope/update',
      ).invokeMethod<String>('bonusDeviceId');
      if (id == null || id.isEmpty) return null;
      return 'android:' + sha256.convert(utf8.encode(id)).toString();
    }
    return null;
  } catch (_) {
    // Registration can continue without awarding an unidentified device.
    return null;
  }
}
