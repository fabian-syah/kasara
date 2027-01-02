import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;

import '../core/config.dart';

class TvAppVersionInfo {
  const TvAppVersionInfo({
    required this.available,
    required this.versionCode,
    required this.versionName,
    required this.forceUpdate,
    required this.releaseNotes,
    required this.sizeBytes,
    this.sha256,
    this.downloadUrl,
  });

  final bool available;
  final int versionCode;
  final String versionName;
  final bool forceUpdate;
  final String releaseNotes;
  final int sizeBytes;
  final String? sha256;
  final String? downloadUrl;

  factory TvAppVersionInfo.fromJson(Map<String, dynamic> json) {
    return TvAppVersionInfo(
      available: json['available'] == true,
      versionCode: (json['version_code'] as num?)?.toInt() ?? 0,
      versionName: (json['version_name'] as String?)?.trim() ?? '1.0.0',
      forceUpdate: json['force_update'] == true,
      releaseNotes: (json['release_notes'] as String?)?.trim() ?? '',
      sizeBytes: (json['size_bytes'] as num?)?.toInt() ?? 0,
      sha256: (json['sha256'] as String?)?.trim().toLowerCase(),
      downloadUrl: (json['download_url'] as String?)?.trim(),
    );
  }

  bool isNewerThan(int currentVersionCode) {
    return available &&
        downloadUrl != null &&
        downloadUrl!.isNotEmpty &&
        versionCode > currentVersionCode;
  }
}

enum TvUpdatePhase {
  idle,
  available,
  downloading,
  verifying,
  needsPermission,
  readyToInstall,
  error,
}

/// Pure-Flutter + Android MethodChannel in-app APK updater.
/// Checks `GET /api/tv/app-version`, downloads APK with streaming progress,
/// verifies SHA-256 natively, and opens the Android package installer.
class TvUpdateService extends ChangeNotifier {
  TvUpdateService({
    http.Client? client,
    String? baseUrl,
  })  : _client = client ?? http.Client(),
        _baseUrl = baseUrl ?? TvConfig.normalizedApiBaseUrl;

  static const MethodChannel _channel = MethodChannel('com.kasara.tv/updater');
  static const Duration checkInterval = Duration(hours: 6);

  final http.Client _client;
  final String _baseUrl;

  Timer? _periodicTimer;
  int _localVersionCode = 1;
  String _localVersionName = '1.0.0';
  TvAppVersionInfo? _remoteVersion;
  TvUpdatePhase _phase = TvUpdatePhase.idle;
  double _progress = 0;
  String _errorMessage = '';
  String? _downloadedApkPath;
  bool _dismissedForSession = false;

  int get localVersionCode => _localVersionCode;
  String get localVersionName => _localVersionName;
  TvAppVersionInfo? get remoteVersion => _remoteVersion;
  TvUpdatePhase get phase => _phase;
  double get progress => _progress;
  String get errorMessage => _errorMessage;

  bool get shouldShowDialog {
    if (_remoteVersion == null) return false;
    if (_dismissedForSession && !_remoteVersion!.forceUpdate) return false;
    return _phase != TvUpdatePhase.idle;
  }

  void startAutoCheck() {
    // Delay initial check slightly so the TV dashboard paints first.
    Future<void>.delayed(const Duration(seconds: 12), () {
      checkForUpdate();
    });
    _periodicTimer?.cancel();
    _periodicTimer = Timer.periodic(checkInterval, (_) {
      checkForUpdate();
    });
  }

  Future<void> _loadLocalVersion() async {
    try {
      final info = await _channel.invokeMapMethod<String, dynamic>('getVersionInfo');
      if (info != null) {
        _localVersionCode = (info['versionCode'] as num?)?.toInt() ?? _localVersionCode;
        _localVersionName = (info['versionName'] as String?) ?? _localVersionName;
      }
    } catch (_) {
      // Safe fallback in unit tests or non-Android platforms.
    }
  }

  Future<void> checkForUpdate() async {
    if (_phase == TvUpdatePhase.downloading || _phase == TvUpdatePhase.verifying) {
      return;
    }

    await _loadLocalVersion();

    try {
      final uri = Uri.parse('$_baseUrl/tv/app-version');
      final response = await _client.get(uri).timeout(const Duration(seconds: 15));
      if (response.statusCode != 200) return;

      final decoded = jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) return;

      final info = TvAppVersionInfo.fromJson(decoded);
      if (info.isNewerThan(_localVersionCode)) {
        final isNewerRemote = _remoteVersion == null ||
            info.versionCode != _remoteVersion!.versionCode;
        _remoteVersion = info;
        if (isNewerRemote) {
          _dismissedForSession = false;
        }
        _phase = TvUpdatePhase.available;
        _errorMessage = '';
        notifyListeners();
      } else {
        _remoteVersion = null;
        _phase = TvUpdatePhase.idle;
        notifyListeners();
      }
    } catch (_) {
      // Never interrupt the live TV dashboard if version check fails.
    }
  }

  void dismiss() {
    if (_remoteVersion?.forceUpdate == true) return;
    _dismissedForSession = true;
    notifyListeners();
  }

  Future<void> downloadAndInstall() async {
    final remote = _remoteVersion;
    if (remote == null || remote.downloadUrl == null) return;

    _phase = TvUpdatePhase.downloading;
    _progress = 0;
    _errorMessage = '';
    notifyListeners();

    IOSink? sink;
    try {
      final updateDirPath = await _channel.invokeMethod<String>('getUpdateDir');
      if (updateDirPath == null || updateDirPath.isEmpty) {
        throw Exception('Folder cache update tidak tersedia.');
      }
      final apkPath = '$updateDirPath${Platform.pathSeparator}kasara-tv-update.apk';
      final apkFile = File(apkPath);
      if (await apkFile.exists()) {
        await apkFile.delete();
      }

      final request = http.Request('GET', Uri.parse(remote.downloadUrl!));
      final streamed = await _client.send(request).timeout(const Duration(seconds: 30));
      if (streamed.statusCode != 200) {
        throw Exception('Gagal mengunduh APK (HTTP ${streamed.statusCode}).');
      }

      final totalBytes = streamed.contentLength ?? remote.sizeBytes;
      var receivedBytes = 0;
      sink = apkFile.openWrite();

      await for (final chunk in streamed.stream) {
        sink.add(chunk);
        receivedBytes += chunk.length;
        if (totalBytes > 0) {
          final nextProgress = (receivedBytes / totalBytes).clamp(0.0, 1.0);
          if ((nextProgress - _progress).abs() >= 0.02 || nextProgress == 1.0) {
            _progress = nextProgress;
            notifyListeners();
          }
        }
      }
      await sink.flush();
      await sink.close();
      sink = null;

      // Verify SHA-256 natively before launching the installer.
      if (remote.sha256 != null && remote.sha256!.isNotEmpty) {
        _phase = TvUpdatePhase.verifying;
        notifyListeners();

        final actualHash = await _channel.invokeMethod<String>(
          'computeSha256',
          {'path': apkPath},
        );
        if (actualHash == null ||
            actualHash.toLowerCase() != remote.sha256!.toLowerCase()) {
          if (await apkFile.exists()) {
            await apkFile.delete();
          }
          throw Exception('File APK rusak atau checksum SHA-256 tidak cocok.');
        }
      }

      _downloadedApkPath = apkPath;
      await _triggerInstallOrPermission(apkPath);
    } catch (e) {
      await sink?.close();
      _phase = TvUpdatePhase.error;
      _errorMessage = e.toString().replaceFirst('Exception: ', '');
      notifyListeners();
    }
  }

  Future<void> retryInstall() async {
    final path = _downloadedApkPath;
    if (path == null) {
      await downloadAndInstall();
      return;
    }
    await _triggerInstallOrPermission(path);
  }

  Future<void> openInstallPermissionSettings() async {
    try {
      await _channel.invokeMethod<bool>('openInstallPermissionSettings');
    } catch (_) {
      // Ignore if platform rejects opening settings.
    }
  }

  Future<void> _triggerInstallOrPermission(String apkPath) async {
    try {
      final canInstall =
          await _channel.invokeMethod<bool>('canInstallPackages') ?? true;
      if (!canInstall) {
        _phase = TvUpdatePhase.needsPermission;
        notifyListeners();
        return;
      }
      _phase = TvUpdatePhase.readyToInstall;
      notifyListeners();
      await _channel.invokeMethod<bool>('installApk', {'path': apkPath});
    } catch (e) {
      _phase = TvUpdatePhase.error;
      _errorMessage = 'Gagal membuka installer: $e';
      notifyListeners();
    }
  }

  @override
  void dispose() {
    _periodicTimer?.cancel();
    _client.close();
    super.dispose();
  }
}
