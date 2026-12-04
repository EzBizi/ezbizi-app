/// "Title · Role", or the role alone (Jose 2026-12-04). [role] is the API's
/// `{id, name, title}`; a title never changes what the role grants.
String? roleLabel(Object? role) {
  if (role is! Map) return null;
  final name = role['name'] as String?;
  final title = role['title'] as String?;
  if (name == null) return null;
  return title == null || title.isEmpty ? name : '$title · $name';
}
