import 'dart:convert';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:uuid/uuid.dart';
import '../models/tv_models.dart';

/// Persistent storage for Kasara TV.
///
/// - Sensitive identifiers (`token`, `deviceUuid`) live in [FlutterSecureStorage]
///   and are NEVER wiped on generic/network errors.
/// - Non-sensitive preferences (`theme`, `lastMenu`) and JSON caches live in
///   [SharedPreferences].
/// - Call [wipeRevokedState] ONLY when the backend explicitly returns HTTP 403
///   with `code == 'tv_revoked'`.
class TvStorage {
  TvStorage({
    FlutterSecureStorage? secureStorage,
    this._prefs,
  }) : _secure = secureStorage ?? const FlutterSecureStorage();

  static const String _tokenKey = 'kasara_tv_device_token';
  static const String _deviceUuidKey = 'kasara_tv_device_uuid';
  static const String _themeKey = 'kasara_tv_theme_v2';
  static const String _lastMenuKey = 'kasara_tv_last_menu';
  static const String _cachePrefix = 'kasara_tv_cache_';
  static const Uuid _uuid = Uuid();

  final FlutterSecureStorage _secure;
  SharedPreferences? _prefs;
  String? _inMemoryDeviceUuid;

  Future<SharedPreferences> _getPrefs() async {
    return _prefs ??= await SharedPreferences.getInstance();
  }

  Future<String?> getToken() async {
    try {
      final token = await _secure.read(key: _tokenKey);
      if (token == null || token.trim().isEmpty) return null;
      return token;
    } catch (_) {
      // Never wipe token on transient keystore/storage read errors.
      return null;
    }
  }

  Future<void> setToken(String token) async {
    await _secure.write(key: _tokenKey, value: token);
  }

  Future<String> getOrCreateDeviceUuid() async {
    if (_inMemoryDeviceUuid != null && _inMemoryDeviceUuid!.isNotEmpty) {
      return _inMemoryDeviceUuid!;
    }
    try {
      final existing = await _secure.read(key: _deviceUuidKey);
      if (existing != null && existing.trim().isNotEmpty) {
        _inMemoryDeviceUuid = existing;
        return existing;
      }
    } catch (_) {
      // Proceed to generate a stable in-memory UUID without wiping secure storage.
    }

    final generated = 'tv-${_uuid.v4()}';
    _inMemoryDeviceUuid = generated;
    try {
      await _secure.write(key: _deviceUuidKey, value: generated);
    } catch (_) {
      // Ignore write errors so enrollment can still be attempted.
    }
    return generated;
  }

  Future<String> getTheme() async {
    try {
      final prefs = await _getPrefs();
      return prefs.getString(_themeKey) == 'light' ? 'light' : 'dark';
    } catch (_) {
      return 'dark';
    }
  }

  Future<void> setTheme(String theme) async {
    try {
      final prefs = await _getPrefs();
      await prefs.setString(_themeKey, theme == 'light' ? 'light' : 'dark');
    } catch (_) {
      // Ignore non-critical preference errors.
    }
  }

  Future<String> getLastMenu() async {
    try {
      final prefs = await _getPrefs();
      return prefs.getString(_lastMenuKey) ?? 'dashboard';
    } catch (_) {
      return 'dashboard';
    }
  }

  Future<void> setLastMenu(String menu) async {
    try {
      final prefs = await _getPrefs();
      await prefs.setString(_lastMenuKey, menu);
    } catch (_) {
      // Ignore non-critical preference errors.
    }
  }

  Future<void> saveCacheJson(String key, Map<String, dynamic> data,
      {DateTime? savedAt}) async {
    try {
      final prefs = await _getPrefs();
      final entry = CachedEntry<Map<String, dynamic>>(
        data: data,
        savedAt: (savedAt ?? DateTime.now()).toUtc(),
      );
      await prefs.setString(
        '$_cachePrefix$key',
        jsonEncode(entry.toJson((v) => v)),
      );
    } catch (_) {
      // Ignore quota/serialization errors.
    }
  }

  Future<CachedEntry<Map<String, dynamic>>?> loadCacheJson(String key) async {
    try {
      final prefs = await _getPrefs();
      final raw = prefs.getString('$_cachePrefix$key');
      if (raw == null || raw.isEmpty) return null;
      final decoded = jsonDecode(raw);
      if (decoded is! Map<String, dynamic>) return null;
      final data = decoded['data'];
      final savedAtRaw = decoded['savedAt'] as String?;
      if (data is! Map<String, dynamic> || savedAtRaw == null) return null;
      final savedAt = DateTime.tryParse(savedAtRaw);
      if (savedAt == null) return null;
      return CachedEntry<Map<String, dynamic>>(data: data, savedAt: savedAt);
    } catch (_) {
      return null;
    }
  }

  /// Clear auth token and all cached dashboard/menu payloads.
  ///
  /// ONLY call this when the device has been explicitly revoked (`tv_revoked`).
  Future<void> wipeRevokedState() async {
    try {
      await _secure.delete(key: _tokenKey);
    } catch (_) {
      // Best-effort clear.
    }
    try {
      final prefs = await _getPrefs();
      final keysToRemove = prefs
          .getKeys()
          .where((k) => k.startsWith(_cachePrefix))
          .toList(growable: false);
      for (final k in keysToRemove) {
        await prefs.remove(k);
      }
    } catch (_) {
      // Best-effort clear.
    }
  }
}
