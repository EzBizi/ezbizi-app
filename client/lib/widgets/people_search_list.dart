import 'package:flutter/material.dart';
import '../core/soft_keyboard.dart';

/// A person picker's menu body (Jose 11-24): a search box on top, focused,
/// filtering the names as you type, instead of a long list from "Nobody".
/// [picked] marks who is chosen; [onPick] gets an id, or null for "Nobody"
/// when [nobody] is set. [multi] keeps the menu open and shows checkboxes.
class PeopleSearchList extends StatefulWidget {
  const PeopleSearchList({
    super.key,
    required this.people,
    required this.onPick,
    this.picked = const [],
    this.nobody = false,
    this.multi = false,
    this.keyPrefix = 'person',
  });

  final Map<String, String> people;
  final List<String> picked;
  final bool nobody;
  final bool multi;
  final String keyPrefix;
  final void Function(String? id) onPick;

  /// Other words each person is found by, by id: the start of their email and
  /// their Monday name (Adeline 11-24: "Chris" finds Kristopher). The board
  /// fills it from its people as it loads.
  static final Map<String, String> aliases = {};

  /// The name part of an alias ("eddie Eddie Alvi" -> "Eddie Alvi"): the
  /// first word is the email start, which is never shown (desk 12-02).
  static String? knownAs(String? alias) {
    final i = alias?.indexOf(' ') ?? -1;
    return i < 0 ? null : alias!.substring(i + 1).trim();
  }

  @override
  State<PeopleSearchList> createState() => _PeopleSearchListState();
}

class _PeopleSearchListState extends State<PeopleSearchList> {
  final _q = TextEditingController();

  @override
  void dispose() {
    _q.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final q = _q.text.trim().toLowerCase();
    final shown = [
      for (final p in widget.people.entries)
        if (q.isEmpty ||
            p.value.toLowerCase().contains(q) ||
            (PeopleSearchList.aliases[p.key]?.toLowerCase().contains(q) ??
                false))
          p,
    ];
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(8, 6, 8, 4),
          child: SizedBox(
            width: 260,
            child: TextField(
              key: ValueKey('${widget.keyPrefix}-search'),
              controller: _q,
              autofocus: autofocusOnOpen,
              onChanged: (_) => setState(() {}),
              decoration: const InputDecoration(
                isDense: true,
                hintText: 'Search people',
                prefixIcon: Icon(Icons.search, size: 18),
                border: OutlineInputBorder(),
              ),
            ),
          ),
        ),
        ConstrainedBox(
          constraints: const BoxConstraints(maxHeight: 320),
          child: SingleChildScrollView(
            primary: false,
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (widget.nobody && q.isEmpty)
                  MenuItemButton(
                    onPressed: () => widget.onPick(null),
                    child: const Text('Nobody'),
                  ),
                for (final p in shown)
                  widget.multi
                      ? CheckboxMenuButton(
                          key: ValueKey('${widget.keyPrefix}-${p.key}'),
                          value: widget.picked.contains(p.key),
                          closeOnActivate: false,
                          onChanged: (_) => widget.onPick(p.key),
                          child: Text(_label(p, q)),
                        )
                      : MenuItemButton(
                          key: ValueKey('${widget.keyPrefix}-${p.key}'),
                          onPressed: () => widget.onPick(p.key),
                          child: Text(_label(p, q)),
                        ),
                if (shown.isEmpty)
                  const Padding(
                    padding: EdgeInsets.all(12),
                    child: Text('Nobody by that name'),
                  ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  // Jennine 12-02: a person found by another name ("Eddie" for Adnan Alvi)
  // shows it, or nobody knows the row is them.
  static String _label(MapEntry<String, String> p, String q) {
    final also = PeopleSearchList.knownAs(PeopleSearchList.aliases[p.key]);
    return q.isEmpty || also == null || p.value.toLowerCase().contains(q)
        ? p.value
        : '${p.value} · $also';
  }
}
