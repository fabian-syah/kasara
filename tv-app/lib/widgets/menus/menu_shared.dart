import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../animations/solari_stagger_item.dart';
import '../animations/tv_lottie_badge.dart';

/// Shared empty state card for all secondary menus using [TvLottieBadge.empty].
class MenuEmptyState extends StatelessWidget {
  const MenuEmptyState({
    super.key,
    required this.palette,
    required this.message,
    this.subtitle,
  });

  final TvPalette palette;
  final String message;
  final String? subtitle;

  @override
  Widget build(BuildContext context) {
    return Container(
      decoration: BoxDecoration(
        color: palette.bgCard,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: palette.border),
      ),
      alignment: Alignment.center,
      padding: const EdgeInsets.all(24),
      child: LayoutBuilder(
        builder: (context, constraints) {
          final size = math.min(constraints.maxWidth, constraints.maxHeight);
          final badgeSize = (size * 0.22).clamp(52.0, 96.0);
          final titleSize = (size * 0.048).clamp(16.0, 28.0);
          final subSize = (size * 0.032).clamp(12.0, 18.0);
          return Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TvLottieBadge.empty(
                width: badgeSize,
                height: badgeSize,
                color: palette.accent,
              ),
              const SizedBox(height: 12),
              Text(
                message,
                textAlign: TextAlign.center,
                style: TextStyle(
                  color: palette.textSecondary,
                  fontSize: titleSize,
                  fontWeight: FontWeight.w700,
                ),
              ),
              if (subtitle != null && subtitle!.isNotEmpty) ...[
                const SizedBox(height: 6),
                Text(
                  subtitle!,
                  textAlign: TextAlign.center,
                  style: TextStyle(
                    color: palette.textMuted,
                    fontSize: subSize,
                    fontWeight: FontWeight.w500,
                  ),
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}

/// Loading state card shown while secondary menu data is first loading.
class MenuLoadingState extends StatelessWidget {
  const MenuLoadingState({
    super.key,
    required this.palette,
    this.label = 'Memuat data...',
  });

  final TvPalette palette;
  final String label;

  @override
  Widget build(BuildContext context) {
    return Container(
      decoration: BoxDecoration(
        color: palette.bgCard,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: palette.border),
      ),
      alignment: Alignment.center,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          TvLottieBadge.loading(
            width: 72,
            height: 28,
            color: palette.accent,
          ),
          const SizedBox(height: 12),
          Text(
            label,
            style: TextStyle(
              color: palette.textSecondary,
              fontSize: 18,
              fontWeight: FontWeight.w600,
            ),
          ),
        ],
      ),
    );
  }
}

/// Auto-rotating 2-column grid matching approved Web TV commit `278e7184`.
///
/// Uses [LayoutBuilder] on the actual list container height (never [MediaQuery]
/// screen height or a hardcoded 20-row page size) so rows fill the full card
/// height evenly across 720p, 768p, 1080p, and 4K. The final partial page keeps
/// identical row heights, aligned to the top (filled column-first).
class MenuPaginatedGrid<T> extends StatefulWidget {
  const MenuPaginatedGrid({
    super.key,
    required this.items,
    required this.palette,
    required this.resetKey,
    required this.itemBuilder,
    required this.emptyMessage,
    this.rotationInterval = const Duration(seconds: 8),
    this.onPageChanged,
    this.useMonospaceCard = false,
  });

  final List<T> items;
  final TvPalette palette;
  final Object resetKey;
  final Widget Function(
    BuildContext context,
    T item,
    double rowHeight,
    int globalIndex,
  ) itemBuilder;
  final String emptyMessage;
  final Duration rotationInterval;
  final void Function(int activePage, int totalPages)? onPageChanged;
  final bool useMonospaceCard;

  @override
  State<MenuPaginatedGrid<T>> createState() => _MenuPaginatedGridState<T>();
}

class _MenuPaginatedGridState<T> extends State<MenuPaginatedGrid<T>> {
  int _activePage = 0;
  int _lastTotalPages = 1;
  int _lastPageSize = 12;
  Timer? _rotateTimer;

  @override
  void initState() {
    super.initState();
    _startTimer();
  }

  @override
  void didUpdateWidget(covariant MenuPaginatedGrid<T> oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.resetKey != widget.resetKey) {
      _activePage = 0;
      _notifyPagination(0, _computeTotalPages(_lastPageSize));
      _restartTimer();
    } else if (oldWidget.items.length != widget.items.length) {
      final totalPages = _computeTotalPages(_lastPageSize);
      if (_activePage >= totalPages) {
        _activePage = 0;
      }
      _notifyPagination(_activePage, totalPages);
    }
    if (oldWidget.rotationInterval != widget.rotationInterval) {
      _restartTimer();
    }
  }

  @override
  void dispose() {
    _rotateTimer?.cancel();
    super.dispose();
  }

  int _computeTotalPages(int pageSize) {
    if (widget.items.isEmpty || pageSize <= 0) return 1;
    return (widget.items.length / pageSize).ceil().clamp(1, 999);
  }

  void _startTimer() {
    _rotateTimer?.cancel();
    _rotateTimer = Timer.periodic(widget.rotationInterval, (_) {
      if (!mounted) return;
      final totalPages = _computeTotalPages(_lastPageSize);
      if (totalPages <= 1) return;
      setState(() {
        _activePage = (_activePage + 1) % totalPages;
      });
      _notifyPagination(_activePage, totalPages);
    });
  }

  void _restartTimer() {
    _startTimer();
  }

  void _notifyPagination(int activePage, int totalPages) {
    final callback = widget.onPageChanged;
    if (callback == null) return;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      callback(activePage, totalPages);
    });
  }

  @override
  Widget build(BuildContext context) {
    if (widget.items.isEmpty) {
      _lastTotalPages = 1;
      _notifyPagination(0, 1);
      return MenuEmptyState(
        palette: widget.palette,
        message: widget.emptyMessage,
      );
    }

    return Container(
      decoration: BoxDecoration(
        color: widget.palette.bgCard,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: widget.palette.border),
      ),
      clipBehavior: Clip.antiAlias,
      child: LayoutBuilder(
        builder: (context, outerConstraints) {
          final outerW = outerConstraints.maxWidth;
          final outerH = outerConstraints.maxHeight;
          final vmin = math.min(outerW, outerH) / 100.0;
          final cardPad = (vmin * 2.2).clamp(10.0, 36.0);
          final colGap = (vmin * 1.8).clamp(8.0, 30.0);
          final rowGap = (vmin * 1.2).clamp(6.0, 22.0);

          final innerH = math.max(1.0, outerH - cardPad * 2);

          // Target tall, readable rows from actual container height (~10.5% of card height,
          // matching Web TV's 7.2% of viewport height without reading MediaQuery).
          final targetRowH = (innerH * 0.11).clamp(48.0, 115.0);
          final rowsPerCol = ((innerH + rowGap) / (targetRowH + rowGap))
              .floor()
              .clamp(4, 12);
          final pageSize = rowsPerCol * 2;
          final totalPages = _computeTotalPages(pageSize);

          final safePage = _activePage >= totalPages ? 0 : _activePage;
          if (_lastPageSize != pageSize ||
              _lastTotalPages != totalPages ||
              safePage != _activePage) {
            _lastPageSize = pageSize;
            _lastTotalPages = totalPages;
            if (safePage != _activePage) {
              _activePage = safePage;
            }
            _notifyPagination(safePage, totalPages);
          }

          final start = safePage * pageSize;
          final end = math.min(widget.items.length, start + pageSize);
          final visible = widget.items.sublist(start, end);

          final rowHeight =
              ((innerH - rowGap * (rowsPerCol - 1)) / rowsPerCol).clamp(
            32.0,
            240.0,
          );

          // Column-first layout matching CSS `grid-template-columns: 1fr 1fr; grid-auto-flow: column;`
          Widget buildColumn(int colIndex) {
            return Expanded(
              child: Column(
                mainAxisAlignment: MainAxisAlignment.start,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: List.generate(rowsPerCol, (rowIndex) {
                  final localIndex = colIndex * rowsPerCol + rowIndex;
                  final hasItem = localIndex < visible.length;
                  return Padding(
                    padding: EdgeInsets.only(
                      bottom: rowIndex == rowsPerCol - 1 ? 0 : rowGap,
                    ),
                    child: SizedBox(
                      height: rowHeight,
                      child: hasItem
                          ? SolariStaggerItem(
                              key: ValueKey(
                                '${widget.resetKey}-p$safePage-$localIndex',
                              ),
                              index: localIndex,
                              duration: const Duration(milliseconds: 260),
                              staggerStep: const Duration(milliseconds: 24),
                              offsetY: 8.0,
                              child: widget.itemBuilder(
                                context,
                                visible[localIndex],
                                rowHeight,
                                start + localIndex,
                              ),
                            )
                          : const SizedBox.shrink(),
                    ),
                  );
                }),
              ),
            );
          }

          return Padding(
            padding: EdgeInsets.all(cardPad),
            child: AnimatedSwitcher(
              duration: const Duration(milliseconds: 280),
              switchInCurve: Curves.easeOutCubic,
              switchOutCurve: Curves.easeInCubic,
              child: Row(
                key: ValueKey('${widget.resetKey}-page-$safePage'),
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  buildColumn(0),
                  SizedBox(width: colGap),
                  buildColumn(1),
                ],
              ),
            ),
          );
        },
      ),
    );
  }
}
