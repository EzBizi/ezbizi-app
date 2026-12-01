import 'package:flutter/material.dart';

import 'list_search.dart';

/// One row of a [GrantChecklist].
@immutable
class GrantChecklistItem {
  const GrantChecklistItem({
    required this.id,
    required this.title,
    this.subtitle,
    this.enabled = true,
    this.secondary,
  });

  final String id;
  final String title;

  /// A second line, e.g. the address under an inbox's name. Searched too.
  final String? subtitle;

  /// False for a row this person may not move (it is drawn, not toggled).
  final bool enabled;

  /// Drawn at the end of the row, e.g. a padlock.
  final Widget? secondary;
}

/// The one per-item grant list in the role editor: inboxes, named
/// inspections, phone lines, invitable roles.
///
/// Jose, 2026-11-30: "there should be a search box and a select all option
/// for the inboxes". One widget so every such list carries the same three
/// controls above its rows: a search (hidden at [searchFrom] rows or fewer),
/// a tristate "Select all" that acts on the rows the search leaves visible,
/// and "N of M selected".
class GrantChecklist extends StatefulWidget {
  const GrantChecklist({
    super.key,
    required this.items,
    required this.selected,
    required this.onChanged,
    required this.onSetMany,
    required this.keyPrefix,
    this.rowKey,
    this.searchHint = 'Search',
    this.enabled = true,
    this.titleColor,
    this.searchFrom = 6,
  });

  final List<GrantChecklistItem> items;
  final Set<String> selected;

  /// One row ticked or unticked.
  final void Function(GrantChecklistItem item, bool on) onChanged;

  /// "Select all": every id given goes [on] (only rows that may move).
  final void Function(List<GrantChecklistItem> items, bool on) onSetMany;

  /// Prefixes the keys of the controls, e.g. `grants-inboxes`.
  final String keyPrefix;

  /// The key of one row; defaults to `<keyPrefix>:<id>`.
  final Key Function(GrantChecklistItem item)? rowKey;

  final String searchHint;

  /// False draws every control disabled (a read-only role).
  final bool enabled;
  final Color? titleColor;

  /// The search box shows once the list has at least this many rows.
  final int searchFrom;

  @override
  State<GrantChecklist> createState() => _GrantChecklistState();
}

class _GrantChecklistState extends State<GrantChecklist> {
  final _search = TextEditingController();
  String _query = '';

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  bool _matches(GrantChecklistItem item) {
    if (_query.isEmpty) return true;
    final q = _query.toLowerCase();
    return item.title.toLowerCase().contains(q) ||
        (item.subtitle?.toLowerCase().contains(q) ?? false);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final p = widget.keyPrefix;
    final showSearch = widget.items.length >= widget.searchFrom;
    final visible = [
      for (final item in widget.items)
        if (!showSearch || _matches(item)) item,
    ];
    final movable = [
      for (final item in visible)
        if (item.enabled) item,
    ];
    final ticked = visible.where((i) => widget.selected.contains(i.id)).length;
    final bool? all = visible.isEmpty || ticked == 0
        ? false
        : ticked == visible.length
        ? true
        : null;
    final total = widget.items
        .where((i) => widget.selected.contains(i.id))
        .length;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        if (showSearch)
          Padding(
            padding: const EdgeInsets.only(bottom: 4),
            child: ListSearch(
              key: ValueKey('$p-search'),
              controller: _search,
              hint: widget.searchHint,
              onChanged: (v) => setState(() => _query = v.trim()),
              onClear: () => setState(() {
                _search.clear();
                _query = '';
              }),
            ),
          ),
        Row(
          children: [
            Checkbox(
              key: ValueKey('$p-all'),
              tristate: true,
              value: all,
              onChanged: widget.enabled && movable.isNotEmpty
                  // Mixed or empty ticks everything visible; full unticks it.
                  ? (_) => widget.onSetMany(movable, all != true)
                  : null,
            ),
            Expanded(
              child: Text(
                _query.isEmpty || !showSearch ? 'Select all' : 'Select shown',
                style: theme.textTheme.bodyMedium,
              ),
            ),
            Flexible(
              child: Text(
                '$total of ${widget.items.length} selected',
                key: ValueKey('$p-count'),
                textAlign: TextAlign.end,
                style: theme.textTheme.bodySmall,
              ),
            ),
          ],
        ),
        if (visible.isEmpty)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 8),
            child: Text(
              'Nothing matches “$_query”.',
              style: theme.textTheme.bodySmall,
            ),
          ),
        for (final item in visible)
          CheckboxListTile(
            key: widget.rowKey?.call(item) ?? ValueKey('$p:${item.id}'),
            dense: true,
            contentPadding: EdgeInsets.zero,
            controlAffinity: ListTileControlAffinity.leading,
            value: widget.selected.contains(item.id),
            onChanged: widget.enabled && item.enabled
                ? (on) => widget.onChanged(item, on == true)
                : null,
            title: Text(item.title, style: TextStyle(color: widget.titleColor)),
            subtitle: item.subtitle == null
                ? null
                : Text(item.subtitle!, style: theme.textTheme.bodySmall),
            secondary: item.secondary,
          ),
      ],
    );
  }
}
