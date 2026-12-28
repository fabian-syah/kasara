import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import '../animations/solari_flip_text.dart';
import '../animations/solari_stagger_item.dart';

class RankingBoardCard extends StatefulWidget {
  const RankingBoardCard({
    super.key,
    required this.ranking,
    required this.palette,
    this.pageSize = 20,
    this.rotateInterval = const Duration(seconds: 12),
    this.pad = 16,
    this.rowGap = 3,
  });

  final List<BranchRank> ranking;
  final TvPalette palette;
  final int pageSize;
  final Duration rotateInterval;
  final double pad;
  final double rowGap;

  @override
  State<RankingBoardCard> createState() => _RankingBoardCardState();
}

class _RankingBoardCardState extends State<RankingBoardCard> {
  int _currentPage = 0;
  int _pageFlipKey = 0;
  Timer? _rotateTimer;

  int get _effectivePageSize => widget.pageSize > 0 ? widget.pageSize : 20;

  int get _totalPages =>
      math.max(1, (widget.ranking.length / _effectivePageSize).ceil());

  @override
  void initState() {
    super.initState();
    _rotateTimer = Timer.periodic(widget.rotateInterval, (_) => _nextPage());
  }

  @override
  void didUpdateWidget(covariant RankingBoardCard oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (_currentPage >= _totalPages) {
      _currentPage = 0;
    }
  }

  void _nextPage() {
    if (!mounted || _totalPages <= 1) return;
    setState(() {
      _currentPage = (_currentPage + 1) % _totalPages;
      _pageFlipKey++;
    });
  }

  @override
  void dispose() {
    _rotateTimer?.cancel();
    super.dispose();
  }

  String _formatCompact(num val) {
    final s = val.round().toString();
    final isNeg = s.startsWith('-');
    final digits = isNeg ? s.substring(1) : s;
    final buf = StringBuffer();
    for (int i = 0; i < digits.length; i++) {
      final posFromEnd = digits.length - i;
      buf.write(digits[i]);
      if (posFromEnd > 1 && posFromEnd % 3 == 1) {
        buf.write('.');
      }
    }
    return isNeg ? '-$buf' : buf.toString();
  }

  @override
  Widget build(BuildContext context) {
    final p = widget.palette;
    final pageSize = _effectivePageSize;
    final start = _currentPage * pageSize;
    final visible = <BranchRank?>[];
    for (int i = 0; i < pageSize; i++) {
      final idx = start + i;
      visible.add(idx < widget.ranking.length ? widget.ranking[idx] : null);
    }

    final boardBg = p.isDark ? const Color(0xFF0F0E0C) : p.bgCard;

    return Container(
      padding: EdgeInsets.symmetric(
        horizontal: widget.pad,
        vertical: (widget.pad * 0.7).clamp(8.0, 26.0),
      ),
      decoration: BoxDecoration(
        color: boardBg,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: p.border),
      ),
      child: LayoutBuilder(
        builder: (context, constraints) {
          final h = constraints.maxHeight;
          final headerSize = (h * 0.022).clamp(10.0, 17.0);
          final colHeaderSize = (h * 0.017).clamp(9.0, 13.0);
          final rowRankSize = (h * 0.024).clamp(10.0, 20.0);
          final rowTextSize = (h * 0.025).clamp(10.5, 22.0);
          final rankColWidth = (constraints.maxWidth * 0.13).clamp(30.0, 54.0);

          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Container(
                padding: EdgeInsets.only(bottom: (widget.rowGap * 1.6).clamp(4.0, 12.0)),
                decoration: BoxDecoration(
                  border: Border(
                    bottom: BorderSide(
                      color: p.isDark
                          ? const Color(0xFF26231F)
                          : const Color(0xFFDAD4C9),
                    ),
                  ),
                ),
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Text(
                      'ALL RANKING CABANG',
                      style: TextStyle(
                        color: p.isDark ? const Color(0xFFDBD6CC) : p.textPrimary,
                        fontSize: headerSize,
                        fontWeight: FontWeight.w800,
                        letterSpacing: 1.8,
                      ),
                    ),
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 9,
                        vertical: 3,
                      ),
                      decoration: BoxDecoration(
                        color: p.isDark
                            ? const Color(0xFF211C14)
                            : const Color(0xFFEFE3C8),
                        borderRadius: BorderRadius.circular(6),
                      ),
                      child: Text(
                        '${_currentPage + 1}/$_totalPages',
                        style: TextStyle(
                          color: p.isDark ? p.accentBright : p.textPrimary,
                          fontSize: (headerSize * 0.85).clamp(9.0, 15.0),
                          fontWeight: FontWeight.w800,
                          fontFeatures: const [FontFeature.tabularFigures()],
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              SizedBox(height: widget.rowGap),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                child: Row(
                  children: [
                    SizedBox(
                      width: rankColWidth,
                      child: Text(
                        'RANK',
                        style: TextStyle(
                          color: p.isDark
                              ? const Color(0xFF8A847A)
                              : p.textSecondary,
                          fontSize: colHeaderSize,
                          fontWeight: FontWeight.w700,
                          letterSpacing: 1.4,
                        ),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        'CABANG',
                        style: TextStyle(
                          color: p.isDark
                              ? const Color(0xFF8A847A)
                              : p.textSecondary,
                          fontSize: colHeaderSize,
                          fontWeight: FontWeight.w700,
                          letterSpacing: 1.4,
                        ),
                      ),
                    ),
                    Text(
                      'OMSET (RP)',
                      textAlign: TextAlign.right,
                      style: TextStyle(
                        color: p.isDark
                            ? const Color(0xFF8A847A)
                            : p.textSecondary,
                        fontSize: colHeaderSize,
                        fontWeight: FontWeight.w700,
                        letterSpacing: 1.4,
                      ),
                    ),
                  ],
                ),
              ),
              SizedBox(height: widget.rowGap),
              Expanded(
                child: Column(
                  children: [
                    for (int i = 0; i < pageSize; i++) ...[
                      if (i > 0) SizedBox(height: widget.rowGap),
                      Expanded(
                        child: _buildRow(
                          index: i,
                          row: visible[i],
                          p: p,
                          rankColWidth: rankColWidth,
                          rowRankSize: rowRankSize,
                          rowTextSize: rowTextSize,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ],
          );
        },
      ),
    );
  }

  Widget _buildRow({
    required int index,
    required BranchRank? row,
    required TvPalette p,
    required double rankColWidth,
    required double rowRankSize,
    required double rowTextSize,
  }) {
    final isTop3Positive =
        row != null && row.rank <= 3 && row.salesOmset > 0;
    final rowBg = isTop3Positive
        ? (p.isDark ? const Color(0xFF1E1A13) : const Color(0xFFEFE3C8))
        : p.isDark
            ? (index.isEven
                ? const Color(0xFF171614)
                : const Color(0xFF131210))
            : (index.isEven
                ? const Color(0xFFEDEAE3)
                : const Color(0xFFF6F4EF));
    final rowBorder = p.isDark
        ? const Color(0xFF23201C)
        : const Color(0xFFDCD6CB);
    final leftAccent = isTop3Positive ? p.accent : rowBorder;

    final rankColor = isTop3Positive
        ? (p.isDark ? p.accentBright : p.textPrimary)
        : (p.isDark ? const Color(0xFF8A847A) : p.textSecondary);
    final omsetColor = row != null && row.salesOmset > 0
        ? (row.rank <= 3
            ? (p.isDark ? p.accentBright : p.textPrimary)
            : (p.isDark ? const Color(0xFFDBD6CC) : p.textPrimary))
        : (p.isDark ? const Color(0xFF4D4841) : const Color(0xFFA39B8E));

    final content = Container(
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: rowBg,
        borderRadius: BorderRadius.circular(5),
        border: Border.all(color: rowBorder, width: 0.7),
      ),
      child: Stack(
        alignment: Alignment.center,
        children: [
          if (isTop3Positive)
            Positioned(
              left: 0,
              top: 0,
              bottom: 0,
              width: p.isDark ? 2.5 : 3.5,
              child: DecoratedBox(
                decoration: BoxDecoration(color: leftAccent),
              ),
            ),
          Positioned.fill(
            child: IgnorePointer(
              child: Align(
                alignment: Alignment.center,
                child: Container(
                  height: 0.8,
                  color: p.isDark
                      ? const Color(0xFF000000).withValues(alpha: 0.35)
                      : const Color(0xFF000000).withValues(alpha: 0.04),
                ),
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 8),
            child: Row(
              children: [
                SizedBox(
                  width: rankColWidth,
                  child: Text(
                    row != null ? row.rank.toString().padLeft(2, '0') : '--',
                    style: TextStyle(
                      color: rankColor,
                      fontSize: rowRankSize,
                      fontWeight: FontWeight.w900,
                      height: 1.0,
                      fontFeatures: const [FontFeature.tabularFigures()],
                    ),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: row != null
                      ? SolariFlipText(
                          row.name.toUpperCase(),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(
                            color: p.textPrimary,
                            fontSize: rowTextSize,
                            fontWeight: FontWeight.w700,
                            letterSpacing: 0.5,
                            height: 1.0,
                          ),
                        )
                      : const SizedBox.shrink(),
                ),
                const SizedBox(width: 8),
                if (row != null)
                  SolariFlipText(
                    _formatCompact(row.salesOmset),
                    textAlign: TextAlign.right,
                    maxLines: 1,
                    overflow: TextOverflow.clip,
                    style: TextStyle(
                      color: omsetColor,
                      fontSize: rowTextSize,
                      fontWeight: FontWeight.w900,
                      height: 1.0,
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
    );

    if (_pageFlipKey == 0) return content;

    return SolariStaggerItem(
      key: ValueKey('rank-p$_pageFlipKey-r$index'),
      index: index,
      staggerStep: const Duration(milliseconds: 18),
      maxStaggerIndex: 20,
      offsetY: 6,
      duration: const Duration(milliseconds: 240),
      child: content,
    );
  }
}
