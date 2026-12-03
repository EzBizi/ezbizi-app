import 'package:flutter/foundation.dart';

/// What the person is looking at, for EzAI (Jose 12-03, phase 2): the screen
/// (the shell's selection) and the record open on it, if any. "This job",
/// "this lead" in a question mean that one. Set by the shell and by the
/// screens that open one record (Jobs, Customers, Leads, Task Board).
typedef EzAiHere = ({String? module, String? type, String? id});

final ValueNotifier<EzAiHere> ezAiHere = ValueNotifier((
  module: null,
  type: null,
  id: null,
));

/// The screen changed: the record of the last one no longer applies.
void ezAiOnScreen(String? module) {
  if (ezAiHere.value.module == module) return;
  ezAiHere.value = (module: module, type: null, id: null);
}

/// A record opened (id) or closed (null) on the current screen.
void ezAiLookAt(String type, String? id) {
  ezAiHere.value = (
    module: ezAiHere.value.module,
    type: id == null ? null : type,
    id: id,
  );
}

/// The field EzAI sends: `jobs`, or `jobs:job:<id>`.
String? ezAiHereField() {
  final h = ezAiHere.value;
  if (h.module == null) return null;
  return h.id == null ? h.module : '${h.module}:${h.type}:${h.id}';
}
