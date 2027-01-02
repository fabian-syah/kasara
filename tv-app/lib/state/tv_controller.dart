import 'dart:async';
import 'dart:convert';
import 'package:flutter/foundation.dart';
import '../core/storage.dart';
import '../core/tokens.dart';
import '../models/tv_models.dart';
import '../services/tv_api_service.dart';
import '../services/tv_realtime_service.dart';

class TvMenuMeta {
  const TvMenuMeta(this.key, this.label);
  final String key;
  final String label;
}

class TvController extends ChangeNotifier {
  TvController({
    TvStorage? storage,
    TvApiService? api,
    DateTime Function()? clockProvider,
  })  : _storage = storage ?? TvStorage(),
        _api = api ?? TvApiService(),
        _clockProvider = clockProvider ?? DateTime.now {
    _clockWib = formatClockWib(_clockProvider());
    _realtime = TvRealtimeService(
      api: _api,
      onUpdate: _handleRealtimeUpdate,
      onConnectionChanged: _handleConnectionChanged,
      onRevoked: _handleRevoked,
      onReauthRequired: _handleReauthRequired,
      getCurrentPage: () => activeMenu,
    );
  }

  static const List<TvMenuMeta> menus = <TvMenuMeta>[
    TvMenuMeta('dashboard', 'Utama'),
    TvMenuMeta('monthly_omset', 'Omset Bulanan'),
    TvMenuMeta('best_product', 'Best Product'),
    TvMenuMeta('angkat_barang', 'Angkat Barang'),
    TvMenuMeta('branch_summary', 'Rangkuman Cabang'),
  ];

  static const List<String> mainPeriods = <String>[
    'today',
    'this_month',
    'last_month',
  ];

  static const List<String> secondaryPeriods = <String>[
    'this_month',
    'last_month',
  ];

  final TvStorage _storage;
  final TvApiService _api;
  final DateTime Function() _clockProvider;
  late final TvRealtimeService _realtime;

  bool isDark = true;
  String activeMenu = 'dashboard';
  String mainPeriod = 'today';
  String secondaryPeriod = 'this_month';

  TvDashboardPayload? dashboard;
  final Map<String, SecondaryMenuPayload> menuCache =
      <String, SecondaryMenuPayload>{};

  bool isOnline = true;
  bool wsConnected = false;
  bool isLoading = false;
  bool isRevoked = false;
  bool isEnrolled = false;
  bool isEnrolling = false;
  String enrollError = '';

  TvPairingSession? pairingSession;
  int pairingRemainingSec = 0;
  Timer? _pairingPollTimer;
  Timer? _pairingTickTimer;

  DateTime? lastUpdatedWib;
  double lastSaleDelta = 0;
  int saleFlashCount = 0;
  bool showHints = false;
  String _clockWib = '';

  Timer? hintTimer;
  Timer? idleTimer;
  Timer? _clockTimer;
  Timer? _deltaTimer;
  bool _initialized = false;
  bool _disposed = false;

  String get clockWib => _clockWib;

  TvPalette get palette => TvPalette.of(isDark);

  int get activeMenuIndex {
    final idx = menus.indexWhere((m) => m.key == activeMenu);
    return idx < 0 ? 0 : idx;
  }

  String get activeMenuLabel => menus[activeMenuIndex].label;

  SecondaryMenuPayload? get currentMenuPayload {
    if (activeMenu == 'dashboard') return null;
    return menuCache['${activeMenu}_$secondaryPeriod'];
  }

  String? get offlineBannerText {
    if (isOnline || lastUpdatedWib == null) return null;
    return 'Offline, data per ${formatTimeHmWib(lastUpdatedWib!)}';
  }

  /// Display title for header.
  ///
  /// IMPORTANT: If cached `today` payload's `businessDate` differs from the
  /// current WIB business date (past 05:00 WIB), NEVER label it "Hari Ini".
  String get displayPeriodTitle {
    if (activeMenu == 'dashboard') {
      if (mainPeriod == 'this_month') {
        return 'Bulan Ini · ${formatMonthId(dashboard?.month)}';
      }
      if (mainPeriod == 'last_month') {
        return 'Bulan Lalu · ${formatMonthId(dashboard?.month)}';
      }

      final dataDate = dashboard?.businessDate ?? '';
      final currentBizDate = businessDateWib(_clockProvider());
      if (dataDate.isNotEmpty && dataDate != currentBizDate) {
        return 'Data ${formatBusinessDateId(dataDate)} (05.00 – 05.00 WIB)';
      }
      final dateLabel = formatBusinessDateId(
        dataDate.isNotEmpty ? dataDate : currentBizDate,
      );
      return 'Hari Ini · $dateLabel (05.00 – 05.00 WIB)';
    }

    final pLabel =
        secondaryPeriod == 'last_month' ? 'Bulan Lalu' : 'Bulan Ini';
    return '$activeMenuLabel · $pLabel';
  }

  Future<void> init() async {
    if (_initialized) return;
    _initialized = true;

    _startClock();
    isDark = (await _storage.getTheme()) == 'dark';

    final savedToken = await _storage.getToken();
    if (savedToken != null && savedToken.isNotEmpty) {
      _api.setToken(savedToken);
      isEnrolled = true;
    }

    await _hydrateCacheForDashboard('today');
    _notify();

    if (!isEnrolled) {
      await startPairingSession();
    }

    if (isEnrolled && !isRevoked) {
      flashHints(const Duration(seconds: 8));
      resetIdleTimer();
      _realtime.start();
      await refreshCurrent('initial');
    }
  }

  void _stopPairingTimers() {
    _pairingPollTimer?.cancel();
    _pairingPollTimer = null;
    _pairingTickTimer?.cancel();
    _pairingTickTimer = null;
  }

  Future<bool> startPairingSession() async {
    if (isEnrolling) return false;
    _stopPairingTimers();
    isEnrolling = true;
    enrollError = '';
    _notify();

    try {
      final uuid = await _storage.getOrCreateDeviceUuid();
      final session = await _api.createPairingSession(deviceUuid: uuid);
      pairingSession = session;
      isRevoked = false;
      isOnline = true;
      enrollError = '';

      void updateRemaining() {
        final diff = session.expiresAt
            .toUtc()
            .difference(DateTime.now().toUtc())
            .inSeconds;
        pairingRemainingSec = diff < 0 ? 0 : diff;
        _notify();
        if (pairingRemainingSec <= 0 && !isEnrolled && !isRevoked) {
          startPairingSession();
        }
      }

      updateRemaining();
      _pairingTickTimer = Timer.periodic(
        const Duration(seconds: 1),
        (_) => updateRemaining(),
      );
      _pairingPollTimer = Timer.periodic(
        Duration(seconds: session.pollIntervalSeconds.clamp(2, 10)),
        (_) => _pollPairingSession(),
      );
      return true;
    } on TvRevokedException catch (e) {
      await _handleRevoked(e.message);
      return false;
    } on TvApiException catch (e) {
      isOnline = false;
      enrollError = e.message;
      _notify();
      return false;
    } catch (_) {
      isOnline = false;
      enrollError = 'Tidak dapat terhubung ke server untuk membuat kode QR.';
      _notify();
      return false;
    } finally {
      isEnrolling = false;
      _notify();
    }
  }

  Future<void> _pollPairingSession() async {
    final session = pairingSession;
    if (session == null || isEnrolled || isRevoked) return;
    try {
      final uuid = await _storage.getOrCreateDeviceUuid();
      final result = await _api.pollPairingSession(
        deviceUuid: uuid,
        pairingCode: session.pairingCode,
        pairingSecret: session.pairingSecret,
      );
      if (result.isApproved) {
        _stopPairingTimers();
        await _storage.setToken(result.token!);
        _api.setToken(result.token);
        pairingSession = null;
        isEnrolled = true;
        isRevoked = false;
        isOnline = true;
        enrollError = '';
        _notify();
        flashHints(const Duration(seconds: 8));
        resetIdleTimer();
        _realtime.start();
        await refreshCurrent('enrolled');
      }
    } on TvRevokedException catch (e) {
      await _handleRevoked(e.message);
    } on TvApiException catch (e) {
      if (e.statusCode == 409 || e.statusCode == 410) {
        await startPairingSession();
      }
    } catch (_) {
      // Retry silently on next poll tick.
    }
  }

  Future<bool> enroll() => startPairingSession();

  static const Set<String> _silentReasons = {
    'reverb',
    'interval_60s',
    'ws_reconnect',
    'reconnect',
    'idle',
  };

  Timer? _reverbDebounceTimer;

  bool _samePayload(Map<String, dynamic>? a, Map<String, dynamic>? b) {
    if (a == null || b == null) return false;
    final copyA = Map<String, dynamic>.from(a)..remove('generated_at');
    final copyB = Map<String, dynamic>.from(b)..remove('generated_at');
    return jsonEncode(copyA) == jsonEncode(copyB);
  }

  Future<void> refreshCurrent([String reason = 'manual']) async {
    if (!isEnrolled || isRevoked) return;
    final silent = _silentReasons.contains(reason);
    await fetchDashboard(mainPeriod, silent: silent);
    if (activeMenu != 'dashboard' && !isRevoked) {
      await fetchMenu(activeMenu, secondaryPeriod, silent: silent);
    }
  }

  Future<void> fetchDashboard(String period, {bool silent = false}) async {
    final cacheKey = 'dashboard_$period';
    if (dashboard == null || dashboard!.period != TvApiService.mapDashboardPeriod(period)) {
      await _hydrateCacheForDashboard(period);
      if (!silent) _notify();
    }

    final showLoading = !silent && dashboard == null;
    if (showLoading) {
      isLoading = true;
      _notify();
    }

    try {
      final next = await _api.fetchDashboard(period);
      final mappedPeriod = TvApiService.mapDashboardPeriod(period);
      final unchanged = _samePayload(dashboard?.toJson(), next.toJson());
      final wasOffline = !isOnline;

      if (!unchanged) {
        final prevOmset =
            dashboard?.period == mappedPeriod ? dashboard?.totalOmset : null;

        if (prevOmset != null && next.totalOmset > prevOmset) {
          lastSaleDelta = next.totalOmset - prevOmset;
          saleFlashCount++;
          _deltaTimer?.cancel();
          _deltaTimer = Timer(const Duration(milliseconds: 4500), () {
            lastSaleDelta = 0;
            _notify();
          });
        }
        dashboard = next;
      }

      final now = _clockProvider();
      lastUpdatedWib = toWib(now);
      isOnline = true;
      await _storage.saveCacheJson(cacheKey, next.toJson(), savedAt: now);

      if (showLoading) {
        isLoading = false;
      }
      if (!unchanged || wasOffline || showLoading) {
        _notify();
      }
    } on TvRevokedException catch (e) {
      await _handleRevoked(e.message);
    } on TvReauthRequiredException catch (e) {
      await _handleReauthRequired(e.message);
    } catch (_) {
      final wasOnline = isOnline;
      isOnline = false;
      if (showLoading) isLoading = false;
      if (wasOnline || showLoading) _notify();
    }
  }

  Future<void> fetchMenu(String menu, String period, {bool silent = false}) async {
    if (menu == 'dashboard') {
      await fetchDashboard(mainPeriod, silent: silent);
      return;
    }

    final cacheKey = '${menu}_$period';
    if (!menuCache.containsKey(cacheKey)) {
      await _hydrateCacheForMenu(menu, period);
      if (!silent) _notify();
    }

    final showLoading = !silent && !menuCache.containsKey(cacheKey);
    if (showLoading) {
      isLoading = true;
      _notify();
    }

    try {
      final next = await _api.fetchMenu(menu, period);
      final unchanged = _samePayload(menuCache[cacheKey]?.toJson(), next.toJson());
      final wasOffline = !isOnline;

      if (!unchanged) {
        menuCache[cacheKey] = next;
      }
      final now = _clockProvider();
      lastUpdatedWib = toWib(now);
      isOnline = true;
      await _storage.saveCacheJson(cacheKey, next.toJson(), savedAt: now);

      if (showLoading) isLoading = false;
      if (!unchanged || wasOffline || showLoading) {
        _notify();
      }
    } on TvRevokedException catch (e) {
      await _handleRevoked(e.message);
    } on TvReauthRequiredException catch (e) {
      await _handleReauthRequired(e.message);
    } catch (_) {
      final wasOnline = isOnline;
      isOnline = false;
      if (showLoading) isLoading = false;
      if (wasOnline || showLoading) _notify();
    }
  }

  Future<void> _hydrateCacheForDashboard(String period) async {
    final cached = await _storage.loadCacheJson('dashboard_$period');
    if (cached == null) return;
    try {
      dashboard = TvDashboardPayload.fromJson(cached.data);
      lastUpdatedWib = toWib(cached.savedAt);
    } catch (_) {
      // Ignore corrupt cache entries.
    }
  }

  Future<void> _hydrateCacheForMenu(String menu, String period) async {
    final cacheKey = '${menu}_$period';
    final cached = await _storage.loadCacheJson(cacheKey);
    if (cached == null) return;
    try {
      menuCache[cacheKey] = SecondaryMenuPayload.fromJson(cached.data);
      lastUpdatedWib ??= toWib(cached.savedAt);
    } catch (_) {
      // Ignore corrupt cache entries.
    }
  }

  void _handleRealtimeUpdate(String reason) {
    if (isRevoked || !isEnrolled) return;
    if (reason == 'reverb') {
      _reverbDebounceTimer?.cancel();
      _reverbDebounceTimer = Timer(const Duration(milliseconds: 250), () {
        if (!isRevoked && isEnrolled) {
          refreshCurrent('reverb');
        }
      });
      return;
    }
    refreshCurrent(reason);
  }

  void _handleConnectionChanged({required bool wsConnected, bool? isOnline}) {
    var changed = false;
    if (this.wsConnected != wsConnected) {
      this.wsConnected = wsConnected;
      changed = true;
    }
    if (isOnline != null && this.isOnline != isOnline) {
      this.isOnline = isOnline;
      changed = true;
    }
    if (changed) _notify();
  }

  Future<void> _handleRevoked(String message) async {
    _realtime.stop();
    await _storage.wipeRevokedState();
    _api.setToken(null);
    dashboard = null;
    menuCache.clear();
    isEnrolled = false;
    isRevoked = true;
    wsConnected = false;
    enrollError = message.isNotEmpty
        ? message
        : 'Akses dicabut. Perangkat TV ini telah dicabut oleh admin.';
    _notify();
  }

  Future<void> _handleReauthRequired(String message) async {
    _realtime.stop();
    await _storage.wipeRevokedState();
    _api.setToken(null);
    dashboard = null;
    menuCache.clear();
    isEnrolled = false;
    isRevoked = false;
    wsConnected = false;
    enrollError = '';
    _notify();
    await startPairingSession();
  }

  // ---------------------------------------------------------------------------
  // Remote navigation & user interaction
  // ---------------------------------------------------------------------------

  void onUserInteraction() {
    resetIdleTimer();
  }

  void resetIdleTimer() {
    idleTimer?.cancel();
    idleTimer = Timer(const Duration(minutes: 5), () {
      goHome();
    });
  }

  void nextMenu() {
    onUserInteraction();
    final nextIdx = (activeMenuIndex + 1) % menus.length;
    activeMenu = menus[nextIdx].key;
    _storage.setLastMenu(activeMenu);
    _notify();
    if (activeMenu == 'dashboard') {
      fetchDashboard(mainPeriod);
    } else {
      fetchMenu(activeMenu, secondaryPeriod);
    }
  }

  void prevMenu() {
    onUserInteraction();
    final prevIdx = (activeMenuIndex - 1 + menus.length) % menus.length;
    activeMenu = menus[prevIdx].key;
    _storage.setLastMenu(activeMenu);
    _notify();
    if (activeMenu == 'dashboard') {
      fetchDashboard(mainPeriod);
    } else {
      fetchMenu(activeMenu, secondaryPeriod);
    }
  }

  void nextPeriod() {
    onUserInteraction();
    if (activeMenu == 'dashboard') {
      final idx = mainPeriods.indexOf(mainPeriod);
      mainPeriod = mainPeriods[(idx + 1) % mainPeriods.length];
      _notify();
      fetchDashboard(mainPeriod);
    } else {
      secondaryPeriod =
          secondaryPeriod == 'this_month' ? 'last_month' : 'this_month';
      _notify();
      fetchMenu(activeMenu, secondaryPeriod);
    }
  }

  void prevPeriod() {
    onUserInteraction();
    if (activeMenu == 'dashboard') {
      final idx = mainPeriods.indexOf(mainPeriod);
      mainPeriod =
          mainPeriods[(idx - 1 + mainPeriods.length) % mainPeriods.length];
      _notify();
      fetchDashboard(mainPeriod);
    } else {
      secondaryPeriod =
          secondaryPeriod == 'this_month' ? 'last_month' : 'this_month';
      _notify();
      fetchMenu(activeMenu, secondaryPeriod);
    }
  }

  void goHome() {
    onUserInteraction();
    activeMenu = 'dashboard';
    mainPeriod = 'today';
    secondaryPeriod = 'this_month';
    _storage.setLastMenu(activeMenu);
    _notify();
    if (isEnrolled && !isRevoked) {
      fetchDashboard('today');
    }
  }

  Future<void> toggleTheme() async {
    onUserInteraction();
    isDark = !isDark;
    await _storage.setTheme(isDark ? 'dark' : 'light');
    _notify();
  }

  void flashHints([Duration duration = const Duration(seconds: 8)]) {
    showHints = true;
    hintTimer?.cancel();
    hintTimer = Timer(duration, () {
      showHints = false;
      _notify();
    });
    _notify();
  }

  void toggleHints() {
    onUserInteraction();
    if (showHints) {
      showHints = false;
      hintTimer?.cancel();
      _notify();
    } else {
      flashHints(const Duration(seconds: 8));
    }
  }

  void _startClock() {
    _clockTimer?.cancel();
    _clockTimer = Timer.periodic(const Duration(seconds: 1), (_) {
      final next = formatClockWib(_clockProvider());
      if (next != _clockWib) {
        _clockWib = next;
        _notify();
      }
    });
  }

  void _notify() {
    if (!_disposed) {
      notifyListeners();
    }
  }

  @override
  void dispose() {
    _disposed = true;
    hintTimer?.cancel();
    idleTimer?.cancel();
    _clockTimer?.cancel();
    _deltaTimer?.cancel();
    _reverbDebounceTimer?.cancel();
    _stopPairingTimers();
    _realtime.dispose();
    _api.dispose();
    super.dispose();
  }
}
