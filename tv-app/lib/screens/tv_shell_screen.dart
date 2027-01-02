import 'dart:async';

import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../core/tokens.dart';
import '../services/tv_update_service.dart';
import '../state/tv_controller.dart';
import '../widgets/animations/tv_lottie_badge.dart';
import '../widgets/tv_update_dialog.dart';
import 'main_dashboard_screen.dart';
import 'secondary_menu_screen.dart';

class TvShellScreen extends StatefulWidget {
  const TvShellScreen({
    super.key,
    required this.controller,
  });

  final TvController controller;

  @override
  State<TvShellScreen> createState() => _TvShellScreenState();
}

class _TvShellScreenState extends State<TvShellScreen> {
  final FocusNode _focusNode = FocusNode(debugLabel: 'tv_shell_focus');
  late final TvUpdateService _updateService;
  Timer? _okHoldTimer;
  bool _okHoldTriggered = false;

  @override
  void initState() {
    super.initState();
    _updateService = TvUpdateService()..addListener(_onUpdateChanged);
    _updateService.startAutoCheck();
    widget.controller.addListener(_onControllerChanged);
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _focusNode.requestFocus();
    });
  }

  void _onControllerChanged() {
    if (mounted) setState(() {});
  }

  void _onUpdateChanged() {
    if (mounted) setState(() {});
  }

  @override
  void dispose() {
    _okHoldTimer?.cancel();
    _updateService.removeListener(_onUpdateChanged);
    _updateService.dispose();
    widget.controller.removeListener(_onControllerChanged);
    _focusNode.dispose();
    super.dispose();
  }

  bool _isSelectKey(LogicalKeyboardKey key) {
    return key == LogicalKeyboardKey.enter ||
        key == LogicalKeyboardKey.numpadEnter ||
        key == LogicalKeyboardKey.select ||
        key == LogicalKeyboardKey.gameButtonA;
  }

  KeyEventResult _handleKeyEvent(FocusNode node, KeyEvent event) {
    if (_updateService.shouldShowDialog) {
      return KeyEventResult.ignored;
    }
    final c = widget.controller;
    final key = event.logicalKey;

    if (event is KeyDownEvent || event is KeyRepeatEvent) {
      c.onUserInteraction();
    }

    if (event is KeyDownEvent) {
      if (key == LogicalKeyboardKey.contextMenu ||
          key == LogicalKeyboardKey.f1 ||
          key == LogicalKeyboardKey.keyH) {
        c.toggleHints();
        return KeyEventResult.handled;
      }
      if (key == LogicalKeyboardKey.keyD) {
        c.toggleTheme();
        return KeyEventResult.handled;
      }
      if (_isSelectKey(key)) {
        _okHoldTriggered = false;
        _okHoldTimer?.cancel();
        _okHoldTimer = Timer(const Duration(seconds: 2), () {
          _okHoldTriggered = true;
          c.toggleTheme();
        });
        return KeyEventResult.handled;
      }
      if (key == LogicalKeyboardKey.arrowRight) {
        c.nextMenu();
        return KeyEventResult.handled;
      }
      if (key == LogicalKeyboardKey.arrowLeft) {
        c.prevMenu();
        return KeyEventResult.handled;
      }
      if (key == LogicalKeyboardKey.arrowUp) {
        c.prevPeriod();
        return KeyEventResult.handled;
      }
      if (key == LogicalKeyboardKey.arrowDown) {
        c.nextPeriod();
        return KeyEventResult.handled;
      }
    } else if (event is KeyUpEvent) {
      if (_isSelectKey(key)) {
        _okHoldTimer?.cancel();
        _okHoldTimer = null;
        if (!_okHoldTriggered) {
          c.goHome();
        }
        return KeyEventResult.handled;
      }
    }

    return KeyEventResult.ignored;
  }

  @override
  Widget build(BuildContext context) {
    final c = widget.controller;
    final p = c.palette;

    return Focus(
      focusNode: _focusNode,
      autofocus: true,
      onKeyEvent: _handleKeyEvent,
      child: Scaffold(
        backgroundColor: p.bgCanvas,
        body: Stack(
          children: [
            SizedBox.expand(
              child: c.isRevoked
                  ? _buildRevokedView(p)
                  : (!c.isEnrolled && c.dashboard == null)
                      ? _buildEnrollView(c, p)
                      : _buildDashboardShell(c, p),
            ),
            if (_updateService.shouldShowDialog)
              Positioned.fill(
                child: TvUpdateDialog(
                  service: _updateService,
                  palette: p,
                ),
              ),
          ],
        ),
      ),
    );
  }

  Widget _buildRevokedView(TvPalette p) {
    return Container(
      color: p.bgCanvas,
      alignment: Alignment.center,
      padding: const EdgeInsets.all(32),
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 560),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 40, vertical: 44),
          decoration: BoxDecoration(
            color: p.bgCard,
            borderRadius: BorderRadius.circular(24),
            border: Border.all(color: const Color(0xFF8B3A3A), width: 1.5),
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 68,
                height: 68,
                decoration: BoxDecoration(
                  color: const Color(0xFF8B3A3A).withValues(alpha: 0.18),
                  borderRadius: BorderRadius.circular(18),
                ),
                child: const Icon(
                  Icons.block_rounded,
                  color: Color(0xFFE07A7A),
                  size: 38,
                ),
              ),
              const SizedBox(height: 22),
              Text(
                'AKSES DICABUT',
                textAlign: TextAlign.center,
                style: TextStyle(
                  color: p.textPrimary,
                  fontSize: 28,
                  fontWeight: FontWeight.w900,
                  letterSpacing: 2.0,
                ),
              ),
              const SizedBox(height: 12),
              Text(
                'Perangkat TV ini telah dicabut oleh administrator. Hubungi admin untuk mendaftarkan ulang perangkat.',
                textAlign: TextAlign.center,
                style: TextStyle(
                  color: p.textSecondary,
                  fontSize: 16,
                  height: 1.4,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildEnrollView(TvController c, TvPalette p) {
    final session = c.pairingSession;
    final mins = c.pairingRemainingSec ~/ 60;
    final secs = (c.pairingRemainingSec % 60).toString().padLeft(2, '0');
    final size = MediaQuery.sizeOf(context);
    final isLandscapeShort = size.width > size.height && size.height < 640;
    final qrSize = isLandscapeShort ? (size.height * 0.62).clamp(130.0, 210.0) : 210.0;

    final qrWidget = session == null
        ? const SizedBox.shrink()
        : Container(
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(
              color: const Color(0xFFF6F4EF),
              borderRadius: BorderRadius.circular(18),
              border: Border.all(color: p.borderHero, width: 2),
            ),
            child: QrImageView(
              data: session.activationUrl,
              size: qrSize,
              backgroundColor: const Color(0xFFF6F4EF),
            ),
          );

    final infoColumn = Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment:
          isLandscapeShort ? CrossAxisAlignment.start : CrossAxisAlignment.center,
      children: [
        Text(
          'AKTIVASI KASARA TV',
          textAlign: isLandscapeShort ? TextAlign.left : TextAlign.center,
          style: TextStyle(
            color: p.textPrimary,
            fontSize: isLandscapeShort ? 20 : 24,
            fontWeight: FontWeight.w900,
            letterSpacing: 2.0,
          ),
        ),
        const SizedBox(height: 8),
        if (c.isEnrolling && session == null) ...[
          TvLottieBadge.loading(width: 60, height: 22, color: p.accent),
          const SizedBox(height: 10),
          Text(
            'Menyiapkan kode QR aktivasi...',
            style: TextStyle(color: p.textSecondary, fontSize: 15),
          ),
        ] else if (session != null) ...[
          Text(
            'Scan QR dengan HP, login, lalu tekan Hubungkan TV.',
            textAlign: isLandscapeShort ? TextAlign.left : TextAlign.center,
            style: TextStyle(color: p.textSecondary, fontSize: 13),
          ),
          if (!isLandscapeShort) ...[
            const SizedBox(height: 18),
            qrWidget,
          ],
          const SizedBox(height: 14),
          Text(
            'KODE AKTIVASI',
            style: TextStyle(
              color: p.textSecondary,
              fontSize: 11,
              fontWeight: FontWeight.w700,
              letterSpacing: 2.0,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            session.pairingCode,
            style: TextStyle(
              color: p.accentBright,
              fontSize: isLandscapeShort ? 26 : 28,
              fontWeight: FontWeight.w900,
              letterSpacing: 5.0,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            'Diperbarui otomatis dalam $mins:$secs',
            style: TextStyle(color: p.textMuted, fontSize: 12),
          ),
        ] else ...[
          Text(
            c.enrollError.isNotEmpty
                ? c.enrollError
                : 'Gagal membuat kode QR aktivasi TV.',
            textAlign: isLandscapeShort ? TextAlign.left : TextAlign.center,
            style: const TextStyle(
              color: Color(0xFFE07A7A),
              fontSize: 15,
              fontWeight: FontWeight.w600,
            ),
          ),
          const SizedBox(height: 18),
          FilledButton(
            onPressed: () => c.startPairingSession(),
            style: FilledButton.styleFrom(
              backgroundColor: p.badgeBg,
              foregroundColor: p.badgeText,
              padding: const EdgeInsets.symmetric(
                horizontal: 28,
                vertical: 14,
              ),
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(14),
              ),
            ),
            child: const Text(
              'COBA LAGI',
              style: TextStyle(
                fontWeight: FontWeight.w900,
                letterSpacing: 1.4,
              ),
            ),
          ),
        ],
      ],
    );

    return Container(
      color: p.bgCanvas,
      alignment: Alignment.center,
      padding: EdgeInsets.all(isLandscapeShort ? 14 : 24),
      child: SingleChildScrollView(
        child: ConstrainedBox(
          constraints: BoxConstraints(maxWidth: isLandscapeShort ? 680 : 540),
          child: Container(
            padding: EdgeInsets.symmetric(
              horizontal: isLandscapeShort ? 24 : 32,
              vertical: isLandscapeShort ? 18 : 34,
            ),
            decoration: BoxDecoration(
              color: p.bgCard,
              borderRadius: BorderRadius.circular(24),
              border: Border.all(color: p.border),
            ),
            child: isLandscapeShort && session != null
                ? Row(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.center,
                    children: [
                      qrWidget,
                      const SizedBox(width: 24),
                      Expanded(child: infoColumn),
                    ],
                  )
                : Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Container(
                        width: 58,
                        height: 58,
                        decoration: BoxDecoration(
                          color: p.badgeBg,
                          borderRadius: BorderRadius.circular(16),
                        ),
                        child: Icon(Icons.tv_rounded,
                            color: p.badgeText, size: 32),
                      ),
                      const SizedBox(height: 16),
                      infoColumn,
                    ],
                  ),
          ),
        ),
      ),
    );
  }

  Widget _buildDashboardShell(TvController c, TvPalette p) {
    final screenSize = MediaQuery.sizeOf(context);
    final isCompact =
        screenSize.width < 900 || screenSize.height > screenSize.width;
    final safeX = isCompact ? 12.0 : TvSpacing.safeX(screenSize);
    final safeY = isCompact ? 10.0 : TvSpacing.safeY(screenSize);
    final gap = isCompact ? 10.0 : TvSpacing.gap(screenSize);
    final pad = isCompact ? 12.0 : TvSpacing.pad(screenSize);
    final rowGap = TvSpacing.rowGap(screenSize);

    final hasDataForCurrentView = c.activeMenu == 'dashboard'
        ? c.dashboard != null
        : c.currentMenuPayload != null;
    final showInitialLoading = !hasDataForCurrentView && c.isLoading;

    return GestureDetector(
      behavior: HitTestBehavior.translucent,
      onHorizontalDragEnd: isCompact
          ? (details) {
              final v = details.primaryVelocity ?? 0;
              if (v < -250) {
                c.nextMenu();
              } else if (v > 250) {
                c.prevMenu();
              }
            }
          : null,
      child: Padding(
        padding: EdgeInsets.symmetric(horizontal: safeX, vertical: safeY),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _buildTopStatusBar(c, p, screenSize),
            if (isCompact) ...[
              const SizedBox(height: 8),
              Row(
                mainAxisAlignment: MainAxisAlignment.end,
                children: [
                  GestureDetector(
                    onTap: () => c.nextPeriod(),
                    child: Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 12,
                        vertical: 6,
                      ),
                      decoration: BoxDecoration(
                        color: p.bgCard,
                        borderRadius: BorderRadius.circular(99),
                        border: Border.all(color: p.border),
                      ),
                      child: Text(
                        'Ganti Periode',
                        style: TextStyle(
                          color: p.accentBright,
                          fontSize: 11,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  GestureDetector(
                    onTap: () => c.toggleTheme(),
                    child: Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 12,
                        vertical: 6,
                      ),
                      decoration: BoxDecoration(
                        color: p.bgCard,
                        borderRadius: BorderRadius.circular(99),
                        border: Border.all(color: p.border),
                      ),
                      child: Icon(
                        c.isDark ? Icons.wb_sunny_outlined : Icons.nightlight_round,
                        size: 14,
                        color: p.accentBright,
                      ),
                    ),
                  ),
                ],
              ),
            ],
            SizedBox(height: gap),
            Expanded(
            child: showInitialLoading
                ? Center(
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        TvLottieBadge.loading(
                          width: 72,
                          height: 28,
                          color: p.accent,
                        ),
                        const SizedBox(height: 14),
                        Text(
                          'Memuat data TV...',
                          style: TextStyle(
                            color: p.textSecondary,
                            fontSize: (screenSize.height * 0.022).clamp(13.0, 22.0),
                            fontWeight: FontWeight.w600,
                            letterSpacing: 1.2,
                          ),
                        ),
                      ],
                    ),
                  )
                : AnimatedSwitcher(
                    duration: MediaQuery.disableAnimationsOf(context)
                        ? Duration.zero
                        : const Duration(milliseconds: 240),
                    switchInCurve: Curves.easeOutCubic,
                    switchOutCurve: Curves.easeInCubic,
                    child: c.activeMenu == 'dashboard'
                        ? MainDashboardScreen(
                            key: ValueKey('main-${c.mainPeriod}'),
                            dashboard: c.dashboard,
                            mainPeriod: c.mainPeriod,
                            palette: p,
                            saleFlashCount: c.saleFlashCount,
                            gap: gap,
                            pad: pad,
                            rowGap: rowGap,
                          )
                        : SecondaryMenuScreen(
                            key: ValueKey(
                              'sec-${c.activeMenu}-${c.secondaryPeriod}',
                            ),
                            controller: c,
                          ),
                  ),
          ),
          if (c.showHints && !isCompact) ...[
            SizedBox(height: gap * 0.8),
            _buildHintBar(c, p, screenSize),
          ],
        ],
      ),
      ),
    );
  }

  Widget _buildTopStatusBar(TvController c, TvPalette p, Size screenSize) {
    final titleSize = (screenSize.height * 0.022).clamp(12.0, 22.0);
    final metaSize = (screenSize.height * 0.017).clamp(10.0, 17.0);
    final offlineText = c.offlineBannerText;

    return Row(
      children: [
        Container(
          width: (titleSize * 0.55).clamp(8.0, 12.0),
          height: (titleSize * 0.55).clamp(8.0, 12.0),
          decoration: BoxDecoration(color: p.accent, shape: BoxShape.circle),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: Text(
            c.displayPeriodTitle.toUpperCase(),
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(
              color: p.textPrimary,
              fontSize: titleSize,
              fontWeight: FontWeight.w900,
              letterSpacing: 1.8,
              height: 1.0,
            ),
          ),
        ),
        if (c.lastSaleDelta > 0) ...[
          Container(
            margin: const EdgeInsets.only(right: 10),
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
            decoration: BoxDecoration(
              color: p.bgHero,
              borderRadius: BorderRadius.circular(999),
              border: Border.all(color: p.borderHero),
            ),
            child: Text(
              '+${formatRupiah(c.lastSaleDelta)}',
              style: TextStyle(
                color: p.accentBright,
                fontSize: metaSize,
                fontWeight: FontWeight.w800,
                fontFeatures: const [FontFeature.tabularFigures()],
                height: 1.0,
              ),
            ),
          ),
        ],
        if (!c.isOnline && offlineText != null && offlineText.isNotEmpty)
          Container(
            margin: const EdgeInsets.only(right: 12),
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
            decoration: BoxDecoration(
              color: const Color(0xFF7A2D2D).withValues(alpha: 0.25),
              borderRadius: BorderRadius.circular(999),
              border: Border.all(
                color: const Color(0xFFE07A7A).withValues(alpha: 0.6),
              ),
            ),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                const Icon(
                  Icons.wifi_off_rounded,
                  color: Color(0xFFE07A7A),
                  size: 14,
                ),
                const SizedBox(width: 6),
                Text(
                  offlineText,
                  style: TextStyle(
                    color: const Color(0xFFE07A7A),
                    fontSize: metaSize,
                    fontWeight: FontWeight.w700,
                    height: 1.0,
                  ),
                ),
              ],
            ),
          )
        else
          Container(
            margin: const EdgeInsets.only(right: 12),
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
            decoration: BoxDecoration(
              color: p.bgHero,
              borderRadius: BorderRadius.circular(999),
              border: Border.all(color: p.borderHero),
            ),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                TvLottieBadge.livePulse(
                  width: (metaSize * 1.25).clamp(14.0, 22.0),
                  height: (metaSize * 1.25).clamp(14.0, 22.0),
                  color: p.accent,
                ),
                const SizedBox(width: 4),
                Text(
                  c.wsConnected ? 'LIVE' : 'ONLINE',
                  style: TextStyle(
                    color: p.isDark ? p.accentBright : p.textPrimary,
                    fontSize: metaSize,
                    fontWeight: FontWeight.w800,
                    letterSpacing: 1.2,
                    height: 1.0,
                  ),
                ),
              ],
            ),
          ),
        Text(
          c.clockWib,
          style: TextStyle(
            color: p.isDark ? const Color(0xFFD8D2C7) : const Color(0xFF36312A),
            fontSize: metaSize,
            fontWeight: FontWeight.w800,
            fontFeatures: const [FontFeature.tabularFigures()],
            height: 1.0,
          ),
        ),
      ],
    );
  }

  Widget _buildHintBar(TvController c, TvPalette p, Size screenSize) {
    final hintSize = (screenSize.height * 0.0155).clamp(10.0, 15.0);
    final periodHint = c.activeMenu == 'dashboard'
        ? 'Hari Ini / Bulan Ini / Bulan Lalu'
        : 'Bulan Ini / Bulan Lalu';

    Widget item(String keyLabel, String desc) {
      return RichText(
        text: TextSpan(
          style: TextStyle(
            fontSize: hintSize,
            color: p.isDark ? const Color(0xFFD8D2C7) : p.textSecondary,
          ),
          children: [
            TextSpan(
              text: '$keyLabel ',
              style: TextStyle(
                color: p.isDark ? p.accentBright : p.accent,
                fontWeight: FontWeight.w800,
              ),
            ),
            TextSpan(text: desc),
          ],
        ),
      );
    }

    return Container(
      padding: EdgeInsets.symmetric(
        horizontal: 18,
        vertical: (screenSize.height * 0.009).clamp(6.0, 12.0),
      ),
      decoration: BoxDecoration(
        color: p.isDark ? const Color(0xFF161513) : p.bgCard,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(
          color: p.isDark ? const Color(0xFF332F29) : p.border,
        ),
      ),
      child: Wrap(
        alignment: WrapAlignment.center,
        spacing: 24,
        runSpacing: 4,
        children: [
          item('← / →', 'Menu'),
          item('↑ / ↓', periodHint),
          item('OK', 'Utama'),
          item('Tahan OK 2d / D', c.isDark ? 'Tema Terang' : 'Tema Gelap'),
          item('Menu / H', 'Sembunyikan'),
        ],
      ),
    );
  }
}
