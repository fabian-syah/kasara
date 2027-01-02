import 'package:material_ui/material_ui.dart';

import '../core/tokens.dart';
import '../services/tv_update_service.dart';

/// Remote-friendly overlay dialog shown only when a newer APK is available.
class TvUpdateDialog extends StatelessWidget {
  const TvUpdateDialog({
    super.key,
    required this.service,
    required this.palette,
  });

  final TvUpdateService service;
  final TvPalette palette;

  String _formatSize(int bytes) {
    if (bytes <= 0) return '—';
    return '${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB';
  }

  @override
  Widget build(BuildContext context) {
    final remote = service.remoteVersion;
    if (remote == null) return const SizedBox.shrink();

    final p = palette;
    final phase = service.phase;
    final pct = (service.progress * 100).round();

    return ColoredBox(
      color: const Color(0xCC000000),
      child: Center(
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 480),
          child: Container(
            margin: const EdgeInsets.all(24),
            padding: const EdgeInsets.all(28),
            decoration: BoxDecoration(
              color: p.bgCard,
              borderRadius: BorderRadius.circular(22),
              border: Border.all(color: p.borderHero, width: 1.5),
            ),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  'UPDATE KASARA TV TERSEDIA',
                  style: TextStyle(
                    color: p.accentBright,
                    fontSize: 13,
                    fontWeight: FontWeight.w800,
                    letterSpacing: 1.6,
                  ),
                ),
                const SizedBox(height: 6),
                Text(
                  'Versi ${remote.versionName} (${_formatSize(remote.sizeBytes)})',
                  style: TextStyle(
                    color: p.textPrimary,
                    fontSize: 22,
                    fontWeight: FontWeight.w900,
                  ),
                ),
                if (remote.releaseNotes.isNotEmpty) ...[
                  const SizedBox(height: 10),
                  Text(
                    remote.releaseNotes,
                    style: TextStyle(color: p.textSecondary, fontSize: 14),
                  ),
                ],
                const SizedBox(height: 18),
                if (phase == TvUpdatePhase.downloading) ...[
                  LinearProgressIndicator(
                    value: service.progress > 0 ? service.progress : null,
                    backgroundColor: p.border,
                    color: p.accent,
                    minHeight: 8,
                    borderRadius: BorderRadius.circular(999),
                  ),
                  const SizedBox(height: 10),
                  Text(
                    'Mengunduh pembaruan... $pct%',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: p.textSecondary, fontSize: 13),
                  ),
                ] else if (phase == TvUpdatePhase.verifying) ...[
                  LinearProgressIndicator(
                    backgroundColor: p.border,
                    color: p.accent,
                    minHeight: 8,
                    borderRadius: BorderRadius.circular(999),
                  ),
                  const SizedBox(height: 10),
                  Text(
                    'Memverifikasi keutuhan file (SHA-256)...',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: p.textSecondary, fontSize: 13),
                  ),
                ] else if (phase == TvUpdatePhase.needsPermission) ...[
                  Text(
                    'Izinkan "Install unknown apps" untuk Kasara TV agar pembaruan bisa dipasang.',
                    style: TextStyle(color: p.accentBright, fontSize: 13),
                  ),
                  const SizedBox(height: 16),
                  Row(
                    children: [
                      Expanded(
                        child: FilledButton(
                          autofocus: true,
                          onPressed: () => service.openInstallPermissionSettings(),
                          style: FilledButton.styleFrom(
                            backgroundColor: p.badgeBg,
                            foregroundColor: p.badgeText,
                            padding: const EdgeInsets.symmetric(vertical: 14),
                          ),
                          child: const Text(
                            'BUKA IZIN',
                            style: TextStyle(fontWeight: FontWeight.w900),
                          ),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: OutlinedButton(
                          onPressed: () => service.retryInstall(),
                          style: OutlinedButton.styleFrom(
                            foregroundColor: p.textPrimary,
                            side: BorderSide(color: p.border),
                            padding: const EdgeInsets.symmetric(vertical: 14),
                          ),
                          child: const Text('PASANG LAGI'),
                        ),
                      ),
                    ],
                  ),
                ] else if (phase == TvUpdatePhase.readyToInstall) ...[
                  Text(
                    'Installer Android terbuka. Tekan Install di layar TV (data & login tetap aman).',
                    style: TextStyle(color: p.textSecondary, fontSize: 13),
                  ),
                  const SizedBox(height: 16),
                  FilledButton(
                    autofocus: true,
                    onPressed: () => service.retryInstall(),
                    style: FilledButton.styleFrom(
                      backgroundColor: p.badgeBg,
                      foregroundColor: p.badgeText,
                      padding: const EdgeInsets.symmetric(vertical: 14),
                    ),
                    child: const Text(
                      'BUKA INSTALLER LAGI',
                      style: TextStyle(fontWeight: FontWeight.w900),
                    ),
                  ),
                ] else ...[
                  if (phase == TvUpdatePhase.error &&
                      service.errorMessage.isNotEmpty) ...[
                    Text(
                      service.errorMessage,
                      style: const TextStyle(
                        color: Color(0xFFE07A7A),
                        fontSize: 13,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                    const SizedBox(height: 14),
                  ],
                  Row(
                    children: [
                      Expanded(
                        child: FilledButton(
                          autofocus: true,
                          onPressed: () => service.downloadAndInstall(),
                          style: FilledButton.styleFrom(
                            backgroundColor: p.badgeBg,
                            foregroundColor: p.badgeText,
                            padding: const EdgeInsets.symmetric(vertical: 14),
                          ),
                          child: Text(
                            phase == TvUpdatePhase.error
                                ? 'COBA LAGI'
                                : 'UNDUH & PASANG',
                            style: const TextStyle(fontWeight: FontWeight.w900),
                          ),
                        ),
                      ),
                      if (!remote.forceUpdate) ...[
                        const SizedBox(width: 12),
                        Expanded(
                          child: OutlinedButton(
                            onPressed: () => service.dismiss(),
                            style: OutlinedButton.styleFrom(
                              foregroundColor: p.textPrimary,
                              side: BorderSide(color: p.border),
                              padding: const EdgeInsets.symmetric(vertical: 14),
                            ),
                            child: const Text('NANTI'),
                          ),
                        ),
                      ],
                    ],
                  ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}
