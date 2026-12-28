/// Compile-time configuration populated via `--dart-define`.
class TvConfig {
  TvConfig._();

  static const String apiBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'https://kasara.app/api',
  );

  static const String reverbHost = String.fromEnvironment(
    'REVERB_HOST',
    defaultValue: 'kasara.app',
  );

  static const int reverbPort = int.fromEnvironment(
    'REVERB_PORT',
    defaultValue: 443,
  );

  static const String reverbAppKey = String.fromEnvironment(
    'REVERB_APP_KEY',
    defaultValue: '',
  );

  static const String reverbScheme = String.fromEnvironment(
    'REVERB_SCHEME',
    defaultValue: 'https',
  );

  static const String tvEnrollKey = String.fromEnvironment(
    'TV_ENROLL_KEY',
    defaultValue: '',
  );

  static const bool enableReverb = bool.fromEnvironment(
    'ENABLE_REVERB',
    defaultValue: true,
  );

  static const String appVersion = String.fromEnvironment(
    'APP_VERSION',
    defaultValue: 'flutter-1.0.0',
  );

  static String get normalizedApiBaseUrl {
    final trimmed = apiBaseUrl.trim();
    return trimmed.endsWith('/')
        ? trimmed.substring(0, trimmed.length - 1)
        : trimmed;
  }

  static bool get useTls => reverbScheme.toLowerCase() == 'https' ||
      reverbScheme.toLowerCase() == 'wss';

  static Uri get reverbUri {
    final scheme = useTls ? 'wss' : 'ws';
    final host = reverbHost.trim();
    final isDefaultPort =
        (useTls && reverbPort == 443) || (!useTls && reverbPort == 80);
    return Uri(
      scheme: scheme,
      host: host,
      port: isDefaultPort ? null : reverbPort,
      path: '/app/$reverbAppKey',
      queryParameters: const {
        'protocol': '7',
        'client': 'flutter',
        'version': '1.0.0',
      },
    );
  }
}
