import 'dart:async';
import 'dart:convert';
import 'package:http/http.dart' as http;
import '../core/config.dart';
import '../models/tv_models.dart';

class TvApiException implements Exception {
  const TvApiException(
    this.message, {
    this.statusCode,
    this.code,
  });

  final String message;
  final int? statusCode;
  final String? code;

  @override
  String toString() =>
      'TvApiException(statusCode: $statusCode, code: $code, message: $message)';
}

/// Thrown ONLY when HTTP status is 403 AND JSON body `code == 'tv_revoked'`.
class TvRevokedException extends TvApiException {
  const TvRevokedException(super.message)
      : super(statusCode: 403, code: 'tv_revoked');
}

/// Thrown when HTTP 403 + `code == 'tv_reauth_required'` (legacy token not created via QR).
class TvReauthRequiredException extends TvApiException {
  const TvReauthRequiredException(super.message)
      : super(statusCode: 403, code: 'tv_reauth_required');
}

class TvApiService {
  TvApiService({
    http.Client? client,
    String? baseUrl,
    this.timeout = const Duration(seconds: 15),
    this._tokenProvider,
  })  : _client = client ?? http.Client(),
        _baseUrl = (baseUrl ?? TvConfig.normalizedApiBaseUrl).replaceAll(
          RegExp(r'/+$'),
          '',
        );

  final http.Client _client;
  final String _baseUrl;
  final Duration timeout;
  final Future<String?> Function()? _tokenProvider;
  String? _token;

  void setToken(String? token) {
    _token = token;
  }

  Future<Map<String, String>> _headers({bool includeAuth = true}) async {
    final headers = <String, String>{
      'Accept': 'application/json',
      'Content-Type': 'application/json',
    };
    if (includeAuth) {
      final token = _token ?? await _tokenProvider?.call();
      if (token != null && token.isNotEmpty) {
        headers['Authorization'] = 'Bearer $token';
      }
    }
    return headers;
  }

  /// Map UI period names (`today`, `this_month`, `last_month`) to backend query params.
  static String mapDashboardPeriod(String period) {
    switch (period) {
      case 'this_month':
      case 'current_month':
        return 'current_month';
      case 'last_month':
      case 'previous_month':
        return 'previous_month';
      default:
        return 'today';
    }
  }

  /// Map UI period names (`this_month`, `last_month`) to backend secondary menu query params.
  static String mapMenuPeriod(String period) {
    switch (period) {
      case 'last_month':
      case 'previous':
      case 'previous_month':
        return 'previous';
      default:
        return 'current';
    }
  }

  Map<String, dynamic> _decodeJsonObject(http.Response res) {
    if (res.body.isEmpty) return <String, dynamic>{};
    try {
      final decoded = jsonDecode(res.body);
      if (decoded is Map<String, dynamic>) return decoded;
      if (decoded is Map) return Map<String, dynamic>.from(decoded);
      return <String, dynamic>{};
    } catch (_) {
      return <String, dynamic>{};
    }
  }

  Never _throwForResponse(http.Response res, Map<String, dynamic> body) {
    final code = body['code']?.toString();
    final message = body['message']?.toString() ??
        'Permintaan ke server gagal (${res.statusCode}).';

    // Strictly throw TvRevokedException ONLY for HTTP 403 + code == 'tv_revoked'.
    if (res.statusCode == 403 && code == 'tv_revoked') {
      throw TvRevokedException(message);
    }
    // Legacy non-QR token must return to QR activation screen.
    if (res.statusCode == 403 && code == 'tv_reauth_required') {
      throw TvReauthRequiredException(message);
    }

    throw TvApiException(
      message,
      statusCode: res.statusCode,
      code: code,
    );
  }

  Future<TvPairingSession> createPairingSession({
    required String deviceUuid,
    String? appVersion,
  }) async {
    final uri = Uri.parse('$_baseUrl/tv/pairing/session');
    final res = await _client
        .post(
          uri,
          headers: await _headers(includeAuth: false),
          body: jsonEncode(<String, dynamic>{
            'device_uuid': deviceUuid,
            'platform': 'flutter',
            'app_version': appVersion ?? TvConfig.appVersion,
          }),
        )
        .timeout(timeout);

    final body = _decodeJsonObject(res);
    if (res.statusCode < 200 || res.statusCode >= 300) {
      _throwForResponse(res, body);
    }

    return TvPairingSession.fromJson(body);
  }

  Future<TvPairingPollResult> pollPairingSession({
    required String deviceUuid,
    required String pairingCode,
    required String pairingSecret,
  }) async {
    final uri = Uri.parse('$_baseUrl/tv/pairing/poll');
    final res = await _client
        .post(
          uri,
          headers: await _headers(includeAuth: false),
          body: jsonEncode(<String, dynamic>{
            'device_uuid': deviceUuid,
            'pairing_code': pairingCode,
            'pairing_secret': pairingSecret,
          }),
        )
        .timeout(timeout);

    final body = _decodeJsonObject(res);
    if (res.statusCode < 200 || res.statusCode >= 300) {
      _throwForResponse(res, body);
    }

    final parsed = TvPairingPollResult.fromJson(body);
    if (parsed.isApproved) {
      _token = parsed.token;
    }
    return parsed;
  }

  Future<TvDashboardPayload> fetchDashboard(String period) async {
    final mapped = mapDashboardPeriod(period);
    final uri = Uri.parse('$_baseUrl/tv/dashboard')
        .replace(queryParameters: <String, String>{'period': mapped});
    final res = await _client
        .get(uri, headers: await _headers())
        .timeout(timeout);

    final body = _decodeJsonObject(res);
    if (res.statusCode < 200 || res.statusCode >= 300) {
      _throwForResponse(res, body);
    }

    return TvDashboardPayload.fromJson(body);
  }

  Future<SecondaryMenuPayload> fetchMenu(String menu, String period) async {
    final mapped = mapMenuPeriod(period);
    final uri = Uri.parse('$_baseUrl/tv/menu/$menu')
        .replace(queryParameters: <String, String>{'period': mapped});
    final res = await _client
        .get(uri, headers: await _headers())
        .timeout(timeout);

    final body = _decodeJsonObject(res);
    if (res.statusCode < 200 || res.statusCode >= 300) {
      _throwForResponse(res, body);
    }

    return SecondaryMenuPayload.fromJson(body);
  }

  Future<void> sendHeartbeat(String currentPage) async {
    final uri = Uri.parse('$_baseUrl/tv/heartbeat');
    final res = await _client
        .post(
          uri,
          headers: await _headers(),
          body: jsonEncode(<String, dynamic>{
            'current_page': currentPage,
            'app_version': TvConfig.appVersion,
            'platform': 'flutter',
          }),
        )
        .timeout(timeout);

    if (res.statusCode < 200 || res.statusCode >= 300) {
      _throwForResponse(res, _decodeJsonObject(res));
    }
  }

  Future<String> authorizePrivateChannel({
    required String socketId,
    required String channelName,
  }) async {
    final uri = Uri.parse('$_baseUrl/tv/broadcasting/auth');
    final res = await _client
        .post(
          uri,
          headers: await _headers(),
          body: jsonEncode(<String, dynamic>{
            'socket_id': socketId,
            'channel_name': channelName,
          }),
        )
        .timeout(timeout);

    final body = _decodeJsonObject(res);
    if (res.statusCode < 200 || res.statusCode >= 300) {
      _throwForResponse(res, body);
    }

    final auth = body['auth']?.toString() ?? '';
    if (auth.isEmpty) {
      throw const TvApiException(
        'Signature auth private channel tidak ditemukan.',
      );
    }
    return auth;
  }

  void dispose() {
    _client.close();
  }
}
