// ignore_for_file: dangling_library_doc_comments
/// Shared, platform-free types for remote file access (the agent half of
/// 2026-10-01-monitoring-files). No `dart:io` here, so the web stub, the
/// `dart:io` reader and the poll service can all import it.

/// A read the agent could not complete, carrying the slug the manager's screen
/// shows — the SAME slugs FilesController validates the answer against:
/// `access_denied`, `not_found`, `too_large`, `unreadable`. The viewer side
/// (file_browser_service.dart) also throws `offline` when no answer comes back.
class FileAccessException implements Exception {
  const FileAccessException(this.slug);

  final String slug;

  @override
  String toString() => 'FileAccessException($slug)';
}

/// What the reader does for one request, injected in tests so the service can
/// be driven without touching a real disk.
abstract interface class FileAccessReader {
  /// Entries of [path] as `{name, is_dir, size_bytes, modified_at}`. An empty
  /// path means "the roots" — the drives on Windows. Throws
  /// [FileAccessException] with a slug the manager will see.
  Future<List<Map<String, Object?>>> list(String path);

  /// [path]'s bytes as `{name, size, content_base64}`, refusing with
  /// `too_large` before reading anything when the file is over [maxBytes].
  ///
  /// With [offset], a PIECE instead: up to [maxBytes] from [offset], as
  /// `{name, size (the whole file), offset, content_base64}` — never too_large.
  /// The viewer asks piece after piece until it has `size` bytes.
  Future<Map<String, Object?>> read(String path, int maxBytes, {int? offset});

  /// Explorer's Quick access for the signed-in user — `{label, path}` for
  /// Desktop, Documents, Downloads, Pictures, Videos, Music that exist. Sent
  /// with the roots listing (Jose, 2026-10-12). Never throws: no links is an
  /// empty list, not a failed drive list.
  Future<List<Map<String, String>>> quickLinks();

  /// Write [bytes] as [name] into [folder] ('' = the user's Desktop) and
  /// return the full path it was saved at (Jose, 2026-12-01: "send over
  /// files"). Never overwrites: an existing name gets " (2)", " (3)" ...
  /// Throws `refused_type` for programs and scripts, `outside_profile` for a
  /// folder outside the signed-in user's own folders.
  Future<String> write(String folder, String name, List<int> bytes);
}

/// Never written to a desktop: anything that runs when opened. The same list
/// FilesController::REFUSED_UPLOAD_TYPES refuses before it is queued.
const refusedUploadTypes = {
  'exe', 'msi', 'bat', 'cmd', 'ps1', 'vbs', 'js', 'scr', 'lnk', 'com', 'pif',
  'cpl', 'hta', 'jse', 'vbe', 'wsf', 'reg',
};

/// "Report.pdf", 2 → "Report (2).pdf"; a name with no extension keeps none.
String numberedName(String name, int n) {
  final dot = name.lastIndexOf('.');
  return dot > 0
      ? '${name.substring(0, dot)} ($n)${name.substring(dot)}'
      : '$name ($n)';
}
