import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:record/record.dart';

/// Tap to talk, tap to stop: the microphone for dictation (EzAI, Jose
/// 2026-12-02). Records one short clip and hands back its bytes; the file is
/// deleted at once, the server transcribes and keeps nothing. A class so a
/// test can stand in for the microphone.
class MicDictation {
  AudioRecorder? _recorder;

  /// False when the microphone was refused.
  Future<bool> start() async {
    final recorder = AudioRecorder();
    if (!await recorder.hasPermission()) {
      await recorder.dispose();
      return false;
    }
    final path = kIsWeb
        ? ''
        : '${(await getTemporaryDirectory()).path}/dictation-${DateTime.now().millisecondsSinceEpoch}.m4a';
    await recorder.start(
      RecordConfig(
        encoder: kIsWeb ? AudioEncoder.opus : AudioEncoder.aacLc,
        numChannels: 1,
        bitRate: 32000,
      ),
      path: path,
    );
    _recorder = recorder;
    return true;
  }

  /// How loud the room is, 0..1, ten times a second while recording: the
  /// listening bars (Jose 12-02), drawn from the real microphone.
  Stream<double> levels() {
    final recorder = _recorder;
    if (recorder == null) return const Stream.empty();
    return recorder
        .onAmplitudeChanged(const Duration(milliseconds: 100))
        .map((a) => ((a.current + 50) / 50).clamp(0.0, 1.0));
  }

  /// The clip as (file name, bytes), or null when nothing was recorded.
  Future<(String, List<int>)?> stop() async {
    final recorder = _recorder;
    _recorder = null;
    if (recorder == null) return null;
    final path = await recorder.stop();
    await recorder.dispose();
    if (path == null) return null;
    if (kIsWeb) {
      return ('dictation.webm', (await http.get(Uri.parse(path))).bodyBytes);
    }
    final file = File(path);
    final bytes = await file.readAsBytes();
    await file.delete();
    return ('dictation.m4a', bytes);
  }

  /// Stop and throw the clip away.
  Future<void> cancel() async {
    await stop(); // the file is already deleted; nothing is sent
  }
}
