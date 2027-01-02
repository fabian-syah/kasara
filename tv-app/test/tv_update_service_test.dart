import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:kasara_tv/services/tv_update_service.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('TvAppVersionInfo', () {
    test('detects newer version when available and downloadUrl present', () {
      final info = TvAppVersionInfo.fromJson({
        'available': true,
        'version_code': 3,
        'version_name': '1.0.2',
        'force_update': false,
        'release_notes': 'Perbaikan minor',
        'size_bytes': 52000000,
        'sha256': 'ABCDEF',
        'download_url': 'https://api.stokps.com/api/tv/app-apk',
      });

      expect(info.isNewerThan(1), isTrue);
      expect(info.isNewerThan(2), isTrue);
      expect(info.isNewerThan(3), isFalse);
      expect(info.sha256, 'abcdef');
    });

    test('returns false when APK unavailable or missing downloadUrl', () {
      final unavailable = TvAppVersionInfo.fromJson({
        'available': false,
        'version_code': 9,
        'version_name': '2.0.0',
        'download_url': 'https://api.stokps.com/api/tv/app-apk',
      });
      expect(unavailable.isNewerThan(1), isFalse);

      final noUrl = TvAppVersionInfo.fromJson({
        'available': true,
        'version_code': 9,
        'version_name': '2.0.0',
        'download_url': '',
      });
      expect(noUrl.isNewerThan(1), isFalse);
    });
  });

  group('TvUpdateService', () {
    test('sets phase to available when server returns newer version', () async {
      final client = MockClient((request) async {
        expect(request.url.path, '/api/tv/app-version');
        return http.Response(
          jsonEncode({
            'available': true,
            'version_code': 2,
            'version_name': '1.0.1',
            'force_update': false,
            'release_notes': 'Update performa',
            'size_bytes': 51000000,
            'sha256': '0123456789abcdef',
            'download_url': 'https://api.stokps.com/api/tv/app-apk',
          }),
          200,
        );
      });

      final service = TvUpdateService(
        client: client,
        baseUrl: 'https://api.stokps.com/api',
      );
      await service.checkForUpdate();

      expect(service.phase, TvUpdatePhase.available);
      expect(service.shouldShowDialog, isTrue);
      expect(service.remoteVersion?.versionName, '1.0.1');

      service.dismiss();
      expect(service.shouldShowDialog, isFalse);
      service.dispose();
    });

    test('cannot dismiss when force_update is true', () async {
      final client = MockClient((request) async {
        return http.Response(
          jsonEncode({
            'available': true,
            'version_code': 5,
            'version_name': '1.2.0',
            'force_update': true,
            'size_bytes': 51000000,
            'download_url': 'https://api.stokps.com/api/tv/app-apk',
          }),
          200,
        );
      });

      final service = TvUpdateService(
        client: client,
        baseUrl: 'https://api.stokps.com/api',
      );
      await service.checkForUpdate();

      expect(service.shouldShowDialog, isTrue);
      service.dismiss();
      expect(service.shouldShowDialog, isTrue);
      service.dispose();
    });
  });
}
