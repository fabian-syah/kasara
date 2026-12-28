import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:wakelock_plus/wakelock_plus.dart';

import 'core/tokens.dart';
import 'screens/tv_shell_screen.dart';
import 'state/tv_controller.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();

  try {
    await WakelockPlus.enable();
  } catch (_) {
    // Safe fallback on environments where wakelock plugin is unavailable.
  }

  try {
    await SystemChrome.setPreferredOrientations(const [
      DeviceOrientation.landscapeLeft,
      DeviceOrientation.landscapeRight,
    ]);
    await SystemChrome.setEnabledSystemUIMode(SystemUiMode.immersiveSticky);
  } catch (_) {
    // Ignore on platforms that reject orientation / UI mode changes.
  }

  final controller = TvController();
  controller.init();

  runApp(KasaraTvApp(controller: controller));
}

class KasaraTvApp extends StatefulWidget {
  const KasaraTvApp({
    super.key,
    required this.controller,
  });

  final TvController controller;

  @override
  State<KasaraTvApp> createState() => _KasaraTvAppState();
}

class _KasaraTvAppState extends State<KasaraTvApp> {
  @override
  void dispose() {
    widget.controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'Kasara TV',
      debugShowCheckedModeBanner: false,
      theme: ThemeData(
        brightness: Brightness.dark,
        scaffoldBackgroundColor: TvPalette.dark.bgCanvas,
        useMaterial3: true,
        colorScheme: ColorScheme.dark(
          surface: TvPalette.dark.bgCard,
          primary: TvPalette.dark.accent,
        ),
      ),
      home: TvShellScreen(controller: widget.controller),
    );
  }
}
