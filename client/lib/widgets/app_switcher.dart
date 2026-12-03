import 'package:flutter/material.dart';

import '../core/app_mode.dart';
import '../core/session.dart';
import '../core/theme.dart';

/// The logo that switches apps (Jose 12-02). Inside the main EzBizi app it is
/// the current app's wordmark with a chevron, and a tap opens the list of
/// apps this person may use, the current one ticked. Anywhere else (a
/// companion app run on its own, or one person with only EzBizi) it is the
/// plain wordmark.
class AppSwitcherMark extends StatelessWidget {
  const AppSwitcherMark({
    super.key,
    required this.session,
    this.size = 20,
    this.compact = false,
  });

  final Session session;
  final double size;

  /// The monogram instead of the wordmark: a phone bar too narrow for the
  /// word keeps the mark and its chevron (Jose 12-03).
  final bool compact;

  static const buttonKey = ValueKey('app-switcher');

  @override
  Widget build(BuildContext context) {
    final mark = compact
        ? EzBiziTheme.monogram(context, size: size + 6)
        : EzBiziTheme.wordmark(context, size: size);
    final apps = AppModes.allowed(session);
    if (!AppModes.hosted || apps.length < 2) return mark;

    return MenuAnchor(
      alignmentOffset: const Offset(0, 8),
      style: MenuStyle(
        padding: const WidgetStatePropertyAll(EdgeInsets.symmetric(vertical: 8)),
        shape: WidgetStatePropertyAll(RoundedRectangleBorder(borderRadius: BorderRadius.circular(18))),
      ),
      menuChildren: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
          child: Text('Switch app', style: Theme.of(context).textTheme.labelLarge),
        ),
        for (final app in apps) _AppRow(app: app),
      ],
      builder: (context, controller, _) => Semantics(
        button: true,
        label: 'Switch app',
        child: InkWell(
          key: buttonKey,
          borderRadius: BorderRadius.circular(10),
          onTap: () => controller.isOpen ? controller.close() : controller.open(),
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 2),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              mark,
              const SizedBox(width: 2),
              Icon(Icons.expand_more, size: size, color: Theme.of(context).colorScheme.onSurfaceVariant),
            ]),
          ),
        ),
      ),
    );
  }
}

class _AppRow extends StatelessWidget {
  const _AppRow({required this.app});
  final AppMode app;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final on = AppModes.mode.value == app;
    return MenuItemButton(
      key: ValueKey('app-switcher:${app.name}'),
      onPressed: on ? null : () => AppModes.set(app),
      style: const ButtonStyle(
        minimumSize: WidgetStatePropertyAll(Size(300, 64)),
        padding: WidgetStatePropertyAll(EdgeInsets.symmetric(horizontal: 16)),
      ),
      leadingIcon: AppTile(app: app),
      trailingIcon: on ? Icon(Icons.check, color: Theme.of(context).colorScheme.primary) : null,
      child: Padding(
        padding: const EdgeInsets.only(left: 6),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(app.label, style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700)),
          Text(app.blurb, style: t.bodySmall),
        ]),
      ),
    );
  }
}

/// An app's tile: the round-12 small icon (Jose 12-03, assets/brand): "Ez" in the
/// app's colour with its small white mark (EzBizi: "Ez" and its arrow) on the
/// dark gradient of the app's hue, the same picture as the 64 px launcher.
class AppTile extends StatelessWidget {
  const AppTile({super.key, required this.app, this.size = 40});
  final AppMode app;
  final double size;

  static String asset(AppMode app) => 'assets/logo/app-tile-${app.name}.png';

  @override
  Widget build(BuildContext context) => ClipRRect(
        borderRadius: BorderRadius.circular(size * 0.22),
        child: Image.asset(asset(app), width: size, height: size, filterQuality: FilterQuality.medium),
      );
}

/// A companion app's tabs as a rail on the left, inside EzBizi on a wide
/// screen (Jose 12-02 on 0695: "the desktop version seems to show the mobile
/// one"). EzBizi's own top bar stays above it; the standalone apps keep their
/// bottom bars.
bool companionWide(BuildContext context) =>
    AppModes.hosted && MediaQuery.sizeOf(context).width >= 900;

class CompanionRail extends StatelessWidget {
  const CompanionRail({super.key, required this.items, required this.index, required this.onTap});

  final List<(IconData, IconData, String)> items;
  final int index;
  final ValueChanged<int> onTap;

  @override
  Widget build(BuildContext context) {
    return NavigationRail(
      key: const ValueKey('companion-rail'),
      selectedIndex: index.clamp(0, items.length - 1),
      onDestinationSelected: onTap,
      labelType: NavigationRailLabelType.all,
      minWidth: 96,
      groupAlignment: -1,
      leading: const SizedBox(height: 8),
      destinations: [
        for (final (icon, selected, label) in items)
          NavigationRailDestination(icon: Icon(icon), selectedIcon: Icon(selected), label: Text(label)),
      ],
    );
  }
}

/// [rail] beside [body], with the rule between them.
Widget railed(Widget rail, Widget body) =>
    Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [rail, const VerticalDivider(width: 1), Expanded(child: body)]);
