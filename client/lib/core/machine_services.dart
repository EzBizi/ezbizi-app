import 'dart:async';

import 'package:flutter/widgets.dart';

import 'api_client.dart';
import 'app_window.dart';
import 'field_tracker.dart';
import 'file_access_service.dart';
import 'file_received_notice.dart';
import 'lighting/lighting_boot.dart';
import 'live_view_service.dart';
import 'monitoring_heartbeat.dart';
import 'phone_call_service.dart';
import 'remote_control_service.dart';
import 'screenshot_service.dart';
import 'session.dart';

/// What one signed-in machine runs: the heartbeat, lighting, field tracking
/// and (unless exempt) screenshots, live view, remote control and files.
///
/// Owned by the sign-in, not by a screen. They used to live in HomeShell, and
/// at the 5 pm auto clock-out the server says `lock`, the app swaps HomeShell
/// for LockScreen, and every desk went silent for the night (desk 12-01).
/// [MachineScope] sits above the lock/shell switch and owns the lifetime.
class MachineServices {
  MachineServices._(this._api, this._userId, bool exempt) {
    heartbeat = MonitoringHeartbeat(_api, screenMonitoringExempt: exempt);
    startLighting(_api);
    heartbeat.onBeat = () {
      PhoneCallService.current.presenceMayHaveChanged();
      // A phone account that just got its first line is picked up within a
      // minute, without a reload (Jose, 2026-11-12).
      unawaited(PhoneCallService.current.syncAccounts());
    };
    _exempt = exempt;
    _startScreenServices();
  }

  late final bool _exempt;
  bool _locked = false;

  /// The services that look at or act on the screen. Never for an exempt
  /// device; never while the clock lock is up (desk 12-01: nobody is
  /// captured off the clock — Jose has not decided that).
  void _startScreenServices() {
    if (_exempt || _locked || _screenshots != null) return;
    // The capture service tells the heartbeat how each attempt went.
    _screenshots = ScreenshotService(_api, onOutcome: heartbeat.reportCapture);
    _liveView = LiveViewService(_api);
    _remoteControl = RemoteControlService(_api);
    _fileAccess = FileAccessService(_api);
    installFileReceivedNotice();
  }

  void _stopScreenServices() {
    _screenshots?.dispose();
    _liveView?.dispose();
    _remoteControl?.dispose();
    _fileAccess?.dispose();
    _screenshots = null;
    _liveView = null;
    _remoteControl = null;
    _fileAccess = null;
  }

  /// The clock lock went up or came down. The heartbeat keeps beating either
  /// way, so the device stays online.
  void setLocked(bool locked) {
    if (locked == _locked) return;
    _locked = locked;
    locked ? _stopScreenServices() : _startScreenServices();
  }

  static MachineServices? current;

  final ApiClient _api;
  final String? _userId;
  late final MonitoringHeartbeat heartbeat;
  FieldTracker? _fieldTracker;
  ScreenshotService? _screenshots;
  LiveViewService? _liveView;
  RemoteControlService? _remoteControl;
  RemoteControlService? get remoteControl => _remoteControl;
  FileAccessService? _fileAccess;

  /// The running services for this sign-in, started if they are not. A
  /// different person (or client) signing in replaces them.
  static MachineServices ensure(ApiClient api, Session session) {
    final userId = session.me?.id;
    final running = current;
    if (running != null && running._api == api && running._userId == userId) {
      return running;
    }
    stop();
    final started = MachineServices._(
      api,
      userId,
      session.me?.screenMonitoringExempt ?? false,
    );
    started._fieldTracker = FieldTracker.startIfPhone(api, session);
    return current = started;
  }

  static void stop() {
    final s = current;
    current = null;
    if (s == null) return;
    s.heartbeat.dispose();
    stopLighting();
    s._fieldTracker?.dispose();
    s._stopScreenServices();
  }
}

/// Keeps [MachineServices] running for as long as somebody is signed in,
/// whichever screen (HomeShell or the clock's LockScreen) is its child.
class MachineScope extends StatefulWidget {
  const MachineScope({
    super.key,
    required this.api,
    required this.session,
    required this.child,
    this.locked = false,
  });

  final ApiClient api;
  final Session session;
  final Widget child;

  /// The time clock's lock is up: the agent beats but stops looking.
  final bool locked;

  @override
  State<MachineScope> createState() => _MachineScopeState();
}

class _MachineScopeState extends State<MachineScope> {
  @override
  void initState() {
    super.initState();
    // A second window shows screens only: the agent runs once, in the first.
    _sync();
  }

  void _sync() {
    if (AppWindow.secondary) return;
    MachineServices.ensure(widget.api, widget.session).setLocked(widget.locked);
  }

  @override
  void didUpdateWidget(MachineScope old) {
    super.didUpdateWidget(old);
    // Another person signing in on the same element gets their own agent;
    // the lock coming down resumes what it paused.
    _sync();
  }

  @override
  void dispose() {
    MachineServices.stop();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
