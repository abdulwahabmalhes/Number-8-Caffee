import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Login token in the OS keychain / Android Keystore instead of plain SharedPreferences.
/// Tokens saved by older app versions are moved over once and removed from prefs.
class TokenStore {
  static const _key = 'auth_token';
  static const _storage = FlutterSecureStorage();

  static Future<String?> read() async {
    try {
      final token = await _storage.read(key: _key);
      if (token != null && token.isNotEmpty) return token;
    } catch (_) {}

    // One-time migration from SharedPreferences.
    final prefs = await SharedPreferences.getInstance();
    final legacy = prefs.getString(_key);
    if (legacy != null && legacy.isNotEmpty) {
      await write(legacy);
      return legacy;
    }
    return null;
  }

  static Future<void> write(String token) async {
    try {
      await _storage.write(key: _key, value: token);
      final prefs = await SharedPreferences.getInstance();
      await prefs.remove(_key);
    } catch (_) {
      // Fallback so login never breaks on a device without secure storage.
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(_key, token);
    }
  }

  static Future<void> clear() async {
    try {
      await _storage.delete(key: _key);
    } catch (_) {}
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_key);
  }
}
