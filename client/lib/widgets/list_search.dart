import 'package:flutter/material.dart';

import '../core/soft_keyboard.dart';

/// The one search box a list carries (UI review 2026-11-02 #4: three styles
/// for the same control — outlined, filled full-width, small filled).
///
/// Outlined, [height] 44 so it lines up with the pickers and chips beside it
/// (the filter-bar height Leads settled on in 6af32366a), about 280 wide on a
/// desktop and the full width on a phone.
class ListSearch extends StatelessWidget {
  const ListSearch({
    super.key,
    this.controller,
    required this.hint,
    this.onChanged,
    this.onSubmitted,
    this.width = 280,
    this.autofocus = false,
    this.onClear,
  });

  final TextEditingController? controller;
  final String hint;
  final ValueChanged<String>? onChanged;
  final ValueChanged<String>? onSubmitted;

  /// The width at a desktop; below [phoneBreak] it takes all it is given.
  final double width;
  final bool autofocus;

  /// When set, a clear button shows while [controller] has text.
  final VoidCallback? onClear;

  static const height = 44.0;
  static const phoneBreak = 600.0;

  @override
  Widget build(BuildContext context) {
    // The rows it narrows are the point of typing: on a phone the field
    // stopped just above the keyboard and every row was under it (Work Hours
    // › Paid Time Off › Balances, mobile review 12-02). On a touch screen the
    // field scrolls up to keep a quarter of the screen below it (measured to
    // fit above the keyboard from a 678 Duo cover up). A phone on its side is
    // too short and keeps Flutter's 20, so the field itself is never pushed
    // off the top; a desk never scrolls on a click. The screen's height, not
    // the keyboard's: inside a Scaffold body MediaQuery's viewInsets is zero.
    final size = MediaQuery.sizeOf(context);
    final field = TextField(
      controller: controller,
      autofocus: autofocus,
      onChanged: onChanged,
      onSubmitted: onSubmitted,
      scrollPadding: EdgeInsets.fromLTRB(
        20,
        20,
        20,
        hasSoftKeyboard() && size.height >= 600 ? size.height / 4 : 20,
      ),
      textInputAction: TextInputAction.search,
      decoration: InputDecoration(
        isDense: true,
        filled: false,
        contentPadding: const EdgeInsets.symmetric(
          horizontal: 12,
          vertical: 12,
        ),
        prefixIcon: const Icon(Icons.search, size: 20),
        hintText: hint,
        suffixIcon: onClear == null || (controller?.text.isEmpty ?? true)
            ? null
            : IconButton(
                icon: const Icon(Icons.clear, size: 18),
                tooltip: 'Clear the search',
                onPressed: onClear,
              ),
      ),
    );
    final phone = size.width < phoneBreak;
    return SizedBox(
      height: height,
      width: phone ? double.infinity : width,
      child: field,
    );
  }
}
