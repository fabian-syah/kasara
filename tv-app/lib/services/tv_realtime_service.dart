import 'dart:async';
import 'dart:convert';
import 'package:flutter/foundation.dart';
import 'package:web_socket_client/web_socket_client.dart';
import '../core/config.dart';
import 'tv_api_service.dart';

/// Reverb (Pusher protocol v7) realtime client + 60s backup reload + 30s heartbeat.
class TvRealtimeService {
  TvRealtimeService({
    required this.api,
    required this.onUpdate,
    required this.onConnectionChanged,
    required this.onRevoked,
    this.onReauthRequired,
    required this.getCurrentPage,
  });

  static const String _privateChannel = 'private-tv-dashboard';

  final TvApiService api;
  final void Function(String reason) onUpdate;
  final void Function({required bool wsConnected, bool? isOnline})
      onConnectionChanged;
  final void Function(String message) onRevoked;
  final void Function(String message)? onReauthRequired;
  final String Function() getCurrentPage;

  WebSocket? _socket;
  StreamSubscription<ConnectionState>? _stateSub;
  StreamSubscription<dynamic>? _messageSub;
  Timer? _backupTimer;
  Timer? _heartbeatTimer;
  bool _started = false;
  bool _wsConnected = false;

  bool get wsConnected => _wsConnected;

  void start() {
    if (_started) return;
    _started = true;

    // Backup reload every 60 seconds regardless of WebSocket status.
    _backupTimer = Timer.periodic(const Duration(seconds: 60), (_) {
      onUpdate('interval_60s');
    });

    // Immediate heartbeat + every 30 seconds.
    _sendHeartbeat();
    _heartbeatTimer = Timer.periodic(const Duration(seconds: 30), (_) {
      _sendHeartbeat();
    });

    if (TvConfig.enableReverb && TvConfig.reverbAppKey.isNotEmpty) {
      _connectWebSocket();
    }
  }

  void _connectWebSocket() {
    try {
      final backoff = BinaryExponentialBackoff(
        initial: const Duration(seconds: 1),
        maximumStep: 5, // 1s, 2s, 4s, 8s, 16s, 32s cap
      );
      _socket = WebSocket(
        TvConfig.reverbUri,
        backoff: backoff,
        pingInterval: const Duration(seconds: 25),
      );

      _stateSub = _socket!.connection.listen((state) {
        if (state is Connected || state is Reconnected) {
          _wsConnected = true;
          onConnectionChanged(wsConnected: true, isOnline: true);
          if (state is Reconnected) {
            onUpdate('ws_reconnect');
          }
        } else if (state is Disconnected ||
            state is Disconnecting ||
            state is Connecting ||
            state is Reconnecting) {
          _wsConnected = false;
          onConnectionChanged(wsConnected: false);
        }
      });

      _messageSub = _socket!.messages.listen(
        _handleMessage,
        onError: (_) {
          _wsConnected = false;
          onConnectionChanged(wsConnected: false);
        },
      );
    } catch (_) {
      _wsConnected = false;
      onConnectionChanged(wsConnected: false);
    }
  }

  Future<void> _handleMessage(dynamic raw) async {
    if (raw is! String || raw.isEmpty) return;
    Map<String, dynamic> envelope;
    try {
      final decoded = jsonDecode(raw);
      if (decoded is! Map) return;
      envelope = Map<String, dynamic>.from(decoded);
    } catch (_) {
      return;
    }

    final event = envelope['event']?.toString() ?? '';

    if (event == 'pusher:ping') {
      _socket?.send(jsonEncode(const {'event': 'pusher:pong', 'data': {}}));
      return;
    }

    if (event == 'pusher:connection_established') {
      final dataMap = _decodeEventData(envelope['data']);
      final socketId = dataMap['socket_id']?.toString() ?? '';
      if (socketId.isNotEmpty) {
        await _subscribePrivateChannel(socketId);
      }
      return;
    }

    if (event == 'tv.updated' || event == '.tv.updated') {
      _wsConnected = true;
      onConnectionChanged(wsConnected: true, isOnline: true);
      onUpdate('reverb');
    }
  }

  Map<String, dynamic> _decodeEventData(dynamic raw) {
    if (raw is Map<String, dynamic>) return raw;
    if (raw is Map) return Map<String, dynamic>.from(raw);
    if (raw is String && raw.isNotEmpty) {
      try {
        final decoded = jsonDecode(raw);
        if (decoded is Map) return Map<String, dynamic>.from(decoded);
      } catch (_) {
        return <String, dynamic>{};
      }
    }
    return <String, dynamic>{};
  }

  Future<void> _subscribePrivateChannel(String socketId) async {
    try {
      final auth = await api.authorizePrivateChannel(
        socketId: socketId,
        channelName: _privateChannel,
      );
      _socket?.send(jsonEncode(<String, dynamic>{
        'event': 'pusher:subscribe',
        'data': <String, dynamic>{
          'auth': auth,
          'channel': _privateChannel,
        },
      }));
    } on TvRevokedException catch (e) {
      stop();
      onRevoked(e.message);
    } on TvReauthRequiredException catch (e) {
      stop();
      onReauthRequired?.call(e.message);
    } catch (_) {
      // Backup 60s polling continues even if Reverb auth temporarily fails.
    }
  }

  Future<void> _sendHeartbeat() async {
    try {
      await api.sendHeartbeat(getCurrentPage());
      onConnectionChanged(wsConnected: _wsConnected, isOnline: true);
    } on TvRevokedException catch (e) {
      stop();
      onRevoked(e.message);
    } on TvReauthRequiredException catch (e) {
      stop();
      onReauthRequired?.call(e.message);
    } catch (e) {
      debugPrint('[TV heartbeat failed] $e');
      onConnectionChanged(wsConnected: _wsConnected, isOnline: false);
    }
  }

  void stop() {
    _started = false;
    _wsConnected = false;
    _backupTimer?.cancel();
    _backupTimer = null;
    _heartbeatTimer?.cancel();
    _heartbeatTimer = null;
    _stateSub?.cancel();
    _stateSub = null;
    _messageSub?.cancel();
    _messageSub = null;
    _socket?.close();
    _socket = null;
  }

  void dispose() {
    stop();
  }
}
