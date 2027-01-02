import 'dart:math' as math;
import 'package:flutter/foundation.dart';
import 'package:flutter/painting.dart';
import 'package:intl/intl.dart';

/// Single source of truth for Kasara TV amber palette tokens.
@immutable
class TvPalette {
  const TvPalette({
    required this.isDark,
    required this.bgCanvas,
    required this.bgCard,
    required this.bgSlat,
    required this.bgHero,
    required this.border,
    required this.borderHero,
    required this.textPrimary,
    required this.textSecondary,
    required this.textMuted,
    required this.accent,
    required this.accentBright,
    required this.accentSoftBg,
    required this.accentZeroBg,
    required this.badgeBg,
    required this.badgeText,
    required this.gridLine,
  });

  final bool isDark;
  final Color bgCanvas;
  final Color bgCard;
  final Color bgSlat;
  final Color bgHero;
  final Color border;
  final Color borderHero;
  final Color textPrimary;
  final Color textSecondary;
  final Color textMuted;
  final Color accent;
  final Color accentBright;
  final Color accentSoftBg;
  final Color accentZeroBg;
  final Color badgeBg;
  final Color badgeText;
  final Color gridLine;

  static const TvPalette dark = TvPalette(
    isDark: true,
    bgCanvas: Color(0xFF0D0D0C),
    bgCard: Color(0xFF141412),
    bgSlat: Color(0xFF1A1917),
    bgHero: Color(0xFF1C1812),
    border: Color(0xFF292622),
    borderHero: Color(0xFF6B532B),
    textPrimary: Color(0xFFEBE8E2),
    textSecondary: Color(0xFF9C968C),
    textMuted: Color(0xFF6D6860),
    accent: Color(0xFFD4A04A),
    accentBright: Color(0xFFE0B56A),
    accentSoftBg: Color(0x38D4A04A), // rgba(212, 160, 74, 0.22)
    accentZeroBg: Color(0x00D4A04A),
    badgeBg: Color(0xFFD4A04A),
    badgeText: Color(0xFF14110C),
    gridLine: Color(0x0FEBE8E2), // rgba(235, 232, 226, 0.06)
  );

  static const TvPalette light = TvPalette(
    isDark: false,
    bgCanvas: Color(0xFFEDEAE3),
    bgCard: Color(0xFFF6F4EF),
    bgSlat: Color(0xFFEDEAE3),
    bgHero: Color(0xFFEFE3C8),
    border: Color(0xFFD6D0C4),
    borderHero: Color(0xFFC4A163),
    textPrimary: Color(0xFF1E1B16),
    textSecondary: Color(0xFF595247),
    textMuted: Color(0xFF736B5E),
    accent: Color(0xFF8F6218),
    accentBright: Color(0xFF8F6218),
    accentSoftBg: Color(0x2E8F6218), // rgba(143, 98, 24, 0.18)
    accentZeroBg: Color(0x008F6218),
    badgeBg: Color(0xFF8F6218),
    badgeText: Color(0xFFF6F4EF),
    gridLine: Color(0x141E1B16), // rgba(30, 27, 22, 0.08)
  );

  static TvPalette of(bool isDark) => isDark ? dark : light;
}

/// Responsive spacing helper matching web `tvTokens.js` clamp/vmin tokens.
class TvSpacing {
  TvSpacing._();

  static double vmin(Size size) => math.min(size.width, size.height);

  static double safeX(Size size) => (size.width * 0.025).clamp(16.0, 96.0);

  static double safeY(Size size) => (size.height * 0.025).clamp(14.0, 54.0);

  static double gap(Size size) => (vmin(size) * 0.014).clamp(8.0, 30.0);

  static double pad(Size size) => (vmin(size) * 0.018).clamp(10.0, 36.0);

  static double rowGap(Size size) => (vmin(size) * 0.005).clamp(2.0, 10.0);
}

final NumberFormat _rupiahNumberFormat = NumberFormat.decimalPattern('id_ID');

/// Format numeric value as Indonesian Rupiah, e.g. `Rp 1.250.000`.
String formatRupiah(num value) {
  final rounded = value.round();
  if (rounded < 0) {
    return '-Rp ${_rupiahNumberFormat.format(rounded.abs())}';
  }
  return 'Rp ${_rupiahNumberFormat.format(rounded)}';
}

/// Format compact axis currency label matching `tvTokens.js`.
String formatAxisCurrency(num value) {
  final n = value.toDouble();
  final abs = n.abs();
  final sign = n < 0 ? '-' : '';
  if (abs >= 1000000000) {
    final s = (abs / 1000000000).toStringAsFixed(1);
    final trimmed = s.endsWith('.0') ? s.substring(0, s.length - 2) : s;
    return '$sign${trimmed}M';
  }
  if (abs >= 1000000) {
    return '$sign${(abs / 1000000).round()}jt';
  }
  if (abs >= 1000) {
    return '$sign${(abs / 1000).round()}rb';
  }
  return '$sign${abs.round()}';
}

/// Remove trademark symbols and normalize iPhone casing.
String cleanProductLabel(String name) {
  return name
      .replaceAll('\u2122', '')
      .replaceAll('™', '')
      .replaceAll(RegExp(r'\biphone\b', caseSensitive: false), 'iPhone')
      .replaceAll(RegExp(r'\s{2,}'), ' ')
      .trim();
}

// ---------------------------------------------------------------------------
// Strict WIB (UTC+7) helpers — completely independent of device local TZ
// ---------------------------------------------------------------------------

const Duration _wibOffset = Duration(hours: 7);
const Duration _businessDayCutoffOffset = Duration(hours: 5);

const List<String> _idMonths = <String>[
  'Januari',
  'Februari',
  'Maret',
  'April',
  'Mei',
  'Juni',
  'Juli',
  'Agustus',
  'September',
  'Oktober',
  'November',
  'Desember',
];

String _twoDigits(int n) => n < 10 ? '0$n' : '$n';

/// Convert any [DateTime] into a UTC-backed [DateTime] whose fields represent WIB (UTC+7).
DateTime toWib(DateTime dt) {
  return dt.toUtc().add(_wibOffset);
}

/// Current wall-clock time in WIB (UTC+7).
DateTime nowWib() => toWib(DateTime.now());

/// Format a [DateTime] as `HH:mm:ss WIB` strictly in UTC+7.
String formatClockWib(DateTime dt) {
  final w = toWib(dt);
  return '${_twoDigits(w.hour)}:${_twoDigits(w.minute)}:${_twoDigits(w.second)} WIB';
}

/// Format a [DateTime] as `HH:mm WIB` strictly in UTC+7.
String formatTimeHmWib(DateTime dt) {
  final w = toWib(dt);
  return '${_twoDigits(w.hour)}:${_twoDigits(w.minute)} WIB';
}

/// Return business date (`YYYY-MM-DD`) in WIB using the 05:00–05:00 cutoff.
///
/// WIB (UTC+7) minus 5 hours == UTC+2.
String businessDateWib(DateTime dt) {
  final shifted = dt.toUtc().add(_wibOffset).subtract(_businessDayCutoffOffset);
  return '${shifted.year}-${_twoDigits(shifted.month)}-${_twoDigits(shifted.day)}';
}

/// Format ISO date `YYYY-MM-DD` as Indonesian display date, e.g. `28 Desember 2026`.
String formatBusinessDateId(String? isoDate) {
  if (isoDate == null || isoDate.isEmpty) return '';
  final parts = isoDate.split('-');
  if (parts.length != 3) return isoDate;
  final y = int.tryParse(parts[0]);
  final m = int.tryParse(parts[1]);
  final d = int.tryParse(parts[2]);
  if (y == null || m == null || d == null || m < 1 || m > 12) return isoDate;
  return '$d ${_idMonths[m - 1]} $y';
}

/// Format `YYYY-MM` as Indonesian month name, e.g. `Desember 2026`.
String formatMonthId(String? ym) {
  if (ym == null || ym.isEmpty) return '';
  final parts = ym.split('-');
  if (parts.length < 2) return ym;
  final y = int.tryParse(parts[0]);
  final m = int.tryParse(parts[1]);
  if (y == null || m == null || m < 1 || m > 12) return ym;
  return '${_idMonths[m - 1]} $y';
}
