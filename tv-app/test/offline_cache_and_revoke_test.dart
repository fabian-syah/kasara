import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:kasara_tv/core/storage.dart';
import 'package:kasara_tv/services/tv_api_service.dart';
import 'package:kasara_tv/state/tv_controller.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _InMemorySecureStorage extends FlutterSecureStorage {
  _InMemorySecureStorage();

  final Map<String, String> _values = <String, String>{};

  @override
  Future<String?> read({
    required String key,
    AppleOptions? iOptions,
    AndroidOptions? aOptions,
    LinuxOptions? lOptions,
    WebOptions? webOptions,
    AppleOptions? mOptions,
    WindowsOptions? wOptions,
  }) async {
    return _values[key];
  }

  @override
  Future<void> write({
    required String key,
    required String? value,
    AppleOptions? iOptions,
    AndroidOptions? aOptions,
    LinuxOptions? lOptions,
    WebOptions? webOptions,
    AppleOptions? mOptions,
    WindowsOptions? wOptions,
  }) async {
    if (value == null) {
      _values.remove(key);
    } else {
      _values[key] = value;
    }
  }

  @override
  Future<void> delete({
    required String key,
    AppleOptions? iOptions,
    AndroidOptions? aOptions,
    LinuxOptions? lOptions,
    WebOptions? webOptions,
    AppleOptions? mOptions,
    WindowsOptions? wOptions,
  }) async {
    _values.remove(key);
  }
}

Map<String, dynamic> _sampleDashboardJson({
  String businessDate = '2026-12-28',
  double totalOmset = 12345678,
}) {
  return <String, dynamic>{
    'period': 'today',
    'chart_mode': 'hourly',
    'business_date': businessDate,
    'month': '2026-12',
    'metric': 'sales_omset',
    'total_omset': totalOmset,
    'total_omset_bersih': totalOmset,
    'total_transactions': 5,
    'total_units': 7,
    'podium': const [],
    'top_3': const [],
    'hourly': const [],
    'categories': const [],
    'best_sellers': const [],
    'ranking': const [],
    'ranking_page_size': 20,
    'ranking_total_pages': 1,
  };
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('TvApiService revoke handling', () {
    test('throws TvRevokedException ONLY for HTTP 403 + code=tv_revoked', () async {
      final client = MockClient((request) async {
        return http.Response(
          jsonEncode({'code': 'tv_revoked', 'message': 'Perangkat dicabut.'}),
          403,
        );
      });
      final api = TvApiService(client: client, baseUrl: 'https://example.test/api');
      addTearDown(api.dispose);

      await expectLater(
        () => api.fetchDashboard('today'),
        throwsA(isA<TvRevokedException>()),
      );
    });

    test('throws generic TvApiException for HTTP 401 or 403 without tv_revoked', () async {
      final client401 = MockClient((request) async {
        return http.Response(
          jsonEncode({'code': 'unauthenticated', 'message': 'Unauthorized'}),
          401,
        );
      });
      final api401 = TvApiService(client: client401, baseUrl: 'https://example.test/api');
      addTearDown(api401.dispose);

      await expectLater(
        () => api401.fetchDashboard('today'),
        throwsA(isA<TvApiException>().having((e) => e is TvRevokedException, 'isRevoked', false)),
      );

      final client403 = MockClient((request) async {
        return http.Response(
          jsonEncode({'code': 'forbidden', 'message': 'Forbidden'}),
          403,
        );
      });
      final api403 = TvApiService(client: client403, baseUrl: 'https://example.test/api');
      addTearDown(api403.dispose);

      await expectLater(
        () => api403.fetchDashboard('today'),
        throwsA(isA<TvApiException>().having((e) => e is TvRevokedException, 'isRevoked', false)),
      );
    });
  });

  group('TvController revoke, offline cache preservation, and stale date title', () {
    test('tv_revoked wipes token and cache and sets isRevoked = true', () async {
      SharedPreferences.setMockInitialValues({});
      final prefs = await SharedPreferences.getInstance();
      final secure = _InMemorySecureStorage();
      final storage = TvStorage(secureStorage: secure, prefs: prefs);

      await storage.setToken('valid-token');
      await storage.saveCacheJson('dashboard_today', _sampleDashboardJson());

      final client = MockClient((request) async {
        return http.Response(
          jsonEncode({'code': 'tv_revoked', 'message': 'Akses dicabut admin'}),
          403,
        );
      });
      final api = TvApiService(
        client: client,
        baseUrl: 'https://example.test/api',
        tokenProvider: storage.getToken,
      );
      final controller = TvController(
        storage: storage,
        api: api,
        clockProvider: () => DateTime.utc(2026, 12, 28, 3, 0, 0),
      );
      addTearDown(controller.dispose);

      controller.isEnrolled = true;
      await controller.fetchDashboard('today');

      expect(controller.isRevoked, isTrue);
      expect(controller.isEnrolled, isFalse);
      expect(controller.dashboard, isNull);
      expect(await storage.getToken(), isNull);
      expect(await storage.loadCacheJson('dashboard_today'), isNull);
    });

    test('generic HTTP 401/403 WITHOUT tv_revoked keeps token and cached data intact', () async {
      for (final statusCode in [401, 403]) {
        SharedPreferences.setMockInitialValues({});
        final prefs = await SharedPreferences.getInstance();
        final secure = _InMemorySecureStorage();
        final storage = TvStorage(secureStorage: secure, prefs: prefs);

        await storage.setToken('keep-me-token');
        await storage.saveCacheJson(
          'dashboard_today',
          _sampleDashboardJson(businessDate: '2026-12-28', totalOmset: 9876543),
        );

        final client = MockClient((request) async {
          return http.Response(
            jsonEncode({'message': 'Temporary auth error'}),
            statusCode,
          );
        });
        final api = TvApiService(
          client: client,
          baseUrl: 'https://example.test/api',
          tokenProvider: storage.getToken,
        );
        final controller = TvController(
          storage: storage,
          api: api,
          clockProvider: () => DateTime.utc(2026, 12, 28, 3, 0, 0),
        );

        controller.isEnrolled = true;
        await controller.fetchDashboard('today');

        expect(controller.isRevoked, isFalse, reason: 'HTTP $statusCode must not revoke');
        expect(controller.isOnline, isFalse);
        expect(controller.dashboard?.totalOmset, 9876543);
        expect(await storage.getToken(), 'keep-me-token');
        expect(await storage.loadCacheJson('dashboard_today'), isNotNull);
        controller.dispose();
      }
    });

    test('stale business-date cache does NOT display "Hari ini"', () async {
      SharedPreferences.setMockInitialValues({});
      final prefs = await SharedPreferences.getInstance();
      final secure = _InMemorySecureStorage();
      final storage = TvStorage(secureStorage: secure, prefs: prefs);

      // Cached payload is from 2026-12-27
      await storage.saveCacheJson(
        'dashboard_today',
        _sampleDashboardJson(businessDate: '2026-12-27'),
      );

      final client = MockClient((request) async => http.Response('offline', 503));
      final api = TvApiService(client: client, baseUrl: 'https://example.test/api');

      // Current time is 2026-12-28 05:10 WIB == 2026-12-27 22:10 UTC (past 05:00 WIB cutoff)
      final controller = TvController(
        storage: storage,
        api: api,
        clockProvider: () => DateTime.utc(2026, 12, 27, 22, 10, 0),
      );
      addTearDown(controller.dispose);

      await controller.fetchDashboard('today');

      expect(controller.displayPeriodTitle.toLowerCase(), isNot(contains('hari ini')));
      expect(controller.displayPeriodTitle, contains('27 Desember 2026'));
    });

    test('matching business-date displays "Hari Ini"', () async {
      SharedPreferences.setMockInitialValues({});
      final prefs = await SharedPreferences.getInstance();
      final secure = _InMemorySecureStorage();
      final storage = TvStorage(secureStorage: secure, prefs: prefs);

      await storage.saveCacheJson(
        'dashboard_today',
        _sampleDashboardJson(businessDate: '2026-12-28'),
      );

      final client = MockClient((request) async => http.Response('offline', 503));
      final api = TvApiService(client: client, baseUrl: 'https://example.test/api');

      // 2026-12-28 05:10 WIB == 2026-12-27 22:10 UTC
      final controller = TvController(
        storage: storage,
        api: api,
        clockProvider: () => DateTime.utc(2026, 12, 27, 22, 10, 0),
      );
      addTearDown(controller.dispose);

      await controller.fetchDashboard('today');

      expect(controller.displayPeriodTitle, contains('Hari Ini'));
      expect(controller.displayPeriodTitle, contains('28 Desember 2026'));
    });

    test('403 tv_reauth_required wipes token & cache, does not revoke, returns to QR screen', () async {
      SharedPreferences.setMockInitialValues({});
      final prefs = await SharedPreferences.getInstance();
      final secure = _InMemorySecureStorage();
      final storage = TvStorage(secureStorage: secure, prefs: prefs);

      await storage.setToken('tv_legacy_token');
      await storage.saveCacheJson(
        'dashboard_today',
        _sampleDashboardJson(businessDate: '2026-12-28'),
      );

      final client = MockClient((request) async {
        if (request.url.path.endsWith('/tv/dashboard')) {
          return http.Response(
            jsonEncode({'code': 'tv_reauth_required', 'message': 'Aktivasi lama tidak lagi berlaku.'}),
            403,
            headers: {'content-type': 'application/json'},
          );
        }
        return http.Response(
          jsonEncode({
            'pairing_code': 'ABCD2345',
            'pairing_secret': 'secret-123',
            'activation_url': 'https://stokps.com/tv/activate?code=ABCD2345',
            'expires_at': DateTime.now().add(const Duration(minutes: 5)).toIso8601String(),
            'poll_interval_seconds': 60,
          }),
          201,
          headers: {'content-type': 'application/json'},
        );
      });

      final api = TvApiService(client: client, baseUrl: 'https://example.test/api');
      final controller = TvController(storage: storage, api: api);
      addTearDown(controller.dispose);

      controller.isEnrolled = true;
      await controller.fetchDashboard('today');

      expect(await storage.getToken(), isNull);
      expect(await storage.loadCacheJson('dashboard_today'), isNull);
      expect(controller.isRevoked, isFalse);
      expect(controller.isEnrolled, isFalse);
      expect(controller.pairingSession?.pairingCode, equals('ABCD2345'));
    });
  });
}
