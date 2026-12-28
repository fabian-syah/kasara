import 'dart:math' as math;

import 'package:flutter/widgets.dart';

import '../core/tokens.dart';
import '../state/tv_controller.dart';
import '../widgets/menus/angkat_barang_view.dart';
import '../widgets/menus/best_product_view.dart';
import '../widgets/menus/branch_summary_view.dart';
import '../widgets/menus/menu_shared.dart';
import '../widgets/menus/monthly_omset_view.dart';

/// Dispatcher screen for the four secondary TV menus:
/// - `monthly_omset` -> [MonthlyOmsetView]
/// - `best_product` -> [BestProductView]
/// - `angkat_barang` -> [AngkatBarangView]
/// - `branch_summary` -> [BranchSummaryView]
///
/// Matches approved Web TV commit `278e7184` with unified amber dark/light
/// tokens from [TvPalette] and [TvSpacing].
class SecondaryMenuScreen extends StatefulWidget {
  const SecondaryMenuScreen({
    super.key,
    required this.controller,
  });

  final TvController controller;

  @override
  State<SecondaryMenuScreen> createState() => _SecondaryMenuScreenState();
}

class _SecondaryMenuScreenState extends State<SecondaryMenuScreen> {
  int _activePage = 0;
  int _totalPages = 1;
  String? _lastMenu;
  String? _lastPeriod;

  static const Map<String, String> _titleMap = {
    'monthly_omset': 'Omset Bulanan',
    'best_product': 'Best Product',
    'angkat_barang': 'Report Angkat Barang',
    'branch_summary': 'Rangkuman Per Cabang',
  };

  bool _isListMenu(String menu) =>
      menu == 'best_product' ||
      menu == 'angkat_barang' ||
      menu == 'branch_summary';

  void _handlePageChanged(int activePage, int totalPages) {
    if (!mounted) return;
    if (_activePage == activePage && _totalPages == totalPages) return;
    setState(() {
      _activePage = activePage;
      _totalPages = totalPages;
    });
  }

  @override
  Widget build(BuildContext context) {
    final controller = widget.controller;
    final palette = controller.palette;
    final menu = controller.activeMenu;
    final period = controller.secondaryPeriod;
    final isCurrent = period == 'this_month' || period == 'current';
    final periodLabel = isCurrent ? 'Bulan Ini' : 'Bulan Lalu';
    final payload = controller.currentMenuPayload;

    if (_lastMenu != menu || _lastPeriod != period) {
      _lastMenu = menu;
      _lastPeriod = period;
      _activePage = 0;
      _totalPages = 1;
    }

    final monthRaw = payload?.month ?? '';
    final monthText = monthRaw.isEmpty ? '' : formatMonthId(monthRaw);
    final subtitleText =
        monthText.isEmpty ? periodLabel : '$periodLabel · $monthText';

    return LayoutBuilder(
      builder: (context, constraints) {
        final size = Size(constraints.maxWidth, constraints.maxHeight);
        final gap = TvSpacing.gap(size);
        final pad = TvSpacing.pad(size);
        final vmin = math.min(size.width, size.height) / 100.0;
        final titleFontSize = (vmin * 3.8).clamp(18.0, 38.0);
        final subtitleFontSize = (vmin * 1.9).clamp(11.0, 17.0);
        final pillFontSize = (vmin * 1.8).clamp(11.0, 16.0);

        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // Header bar matching Web TV TvSecondaryMenu.vue
            Container(
              padding: EdgeInsets.symmetric(
                horizontal: pad,
                vertical: pad * 0.7,
              ),
              decoration: BoxDecoration(
                color: palette.bgCard,
                borderRadius: BorderRadius.circular(16),
                border: Border.all(color: palette.border),
              ),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.center,
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          subtitleText.toUpperCase(),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(
                            color: palette.textSecondary,
                            fontSize: subtitleFontSize,
                            fontWeight: FontWeight.w600,
                            letterSpacing: 1.8,
                          ),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          (_titleMap[menu] ?? menu).toUpperCase(),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(
                            color: palette.textPrimary,
                            fontSize: titleFontSize,
                            fontWeight: FontWeight.w900,
                            letterSpacing: 0.6,
                            height: 1.1,
                          ),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(width: 12),
                  Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      if (_isListMenu(menu) && _totalPages > 1) ...[
                        Container(
                          padding: EdgeInsets.symmetric(
                            horizontal: pillFontSize * 0.9,
                            vertical: pillFontSize * 0.38,
                          ),
                          decoration: BoxDecoration(
                            color: palette.bgHero,
                            borderRadius: BorderRadius.circular(999),
                            border: Border.all(color: palette.borderHero),
                          ),
                          child: Text(
                            'Hal ${_activePage + 1}/$_totalPages',
                            style: TextStyle(
                              color: palette.accentBright,
                              fontSize: pillFontSize,
                              fontWeight: FontWeight.w800,
                              fontFeatures: const [
                                FontFeature.tabularFigures(),
                              ],
                            ),
                          ),
                        ),
                        const SizedBox(width: 8),
                      ],
                      _PeriodPill(
                        label: 'Bulan Ini',
                        active: isCurrent,
                        palette: palette,
                        fontSize: pillFontSize,
                      ),
                      const SizedBox(width: 8),
                      _PeriodPill(
                        label: 'Bulan Lalu',
                        active: !isCurrent,
                        palette: palette,
                        fontSize: pillFontSize,
                      ),
                    ],
                  ),
                ],
              ),
            ),
            SizedBox(height: gap),
            // Body view
            Expanded(
              child: _buildBody(controller, palette, menu, period),
            ),
          ],
        );
      },
    );
  }

  Widget _buildBody(
    TvController controller,
    TvPalette palette,
    String menu,
    String period,
  ) {
    final payload = controller.currentMenuPayload;

    if (controller.isLoading && payload == null) {
      return MenuLoadingState(palette: palette);
    }

    if (payload == null) {
      return MenuEmptyState(
        palette: palette,
        message: 'Belum ada data untuk menu ini',
        subtitle: controller.isOnline
            ? null
            : controller.offlineBannerText,
      );
    }

    switch (menu) {
      case 'monthly_omset':
        return MonthlyOmsetView(
          payload: payload,
          period: period,
          palette: palette,
          nowWib: nowWib(),
        );
      case 'best_product':
        return BestProductView(
          payload: payload,
          period: period,
          palette: palette,
          onPageChanged: _handlePageChanged,
        );
      case 'angkat_barang':
        return AngkatBarangView(
          payload: payload,
          period: period,
          palette: palette,
          onPageChanged: _handlePageChanged,
        );
      case 'branch_summary':
        return BranchSummaryView(
          payload: payload,
          period: period,
          palette: palette,
          onPageChanged: _handlePageChanged,
        );
      default:
        return MenuEmptyState(
          palette: palette,
          message: 'Menu tidak dikenal: $menu',
        );
    }
  }
}

class _PeriodPill extends StatelessWidget {
  const _PeriodPill({
    required this.label,
    required this.active,
    required this.palette,
    required this.fontSize,
  });

  final String label;
  final bool active;
  final TvPalette palette;
  final double fontSize;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: EdgeInsets.symmetric(
        horizontal: fontSize * 1.0,
        vertical: fontSize * 0.38,
      ),
      decoration: BoxDecoration(
        color: active ? palette.badgeBg : const Color(0x00000000),
        borderRadius: BorderRadius.circular(999),
        border: Border.all(
          color: active ? palette.borderHero : palette.border,
        ),
      ),
      child: Text(
        label.toUpperCase(),
        style: TextStyle(
          color: active ? palette.badgeText : palette.textMuted,
          fontSize: fontSize,
          fontWeight: FontWeight.w800,
          letterSpacing: 0.8,
        ),
      ),
    );
  }
}
