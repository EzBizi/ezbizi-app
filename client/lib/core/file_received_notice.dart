import 'file_received_notice_stub.dart'
    if (dart.library.io) 'file_received_notice_io.dart'
    as impl;

/// Wire the "a file was sent to you" notice on the desktop agent (Jose,
/// 2026-12-01). No-op off Windows.
void installFileReceivedNotice() => impl.install();
