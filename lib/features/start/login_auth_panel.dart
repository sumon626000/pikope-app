import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart';
import '../../core/design/pool_city.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/app_state.dart';
import '../../core/app_theme.dart';
import '../../core/bd_phone.dart';
import '../../core/design/design.dart';
import '../../core/env.dart';
import '../../core/phone_countries.dart';
import '../../core/widgets/international_phone_field.dart';
import '../../data/api_client.dart';
import '../../l10n/strings.dart';
import '../misc/legal_screen.dart';
import '../online/session.dart';
import 'forgot_password_screen.dart';

/// Shared phone sign-up / log-in form (full page or home popup).
class LoginAuthPanel extends ConsumerStatefulWidget {
  const LoginAuthPanel({
    super.key,
    required this.compact,
    required this.onAuthenticated,
    this.startInSignUp = false,
    this.onClose,
  });

  final bool compact;
  final bool startInSignUp;
  final VoidCallback onAuthenticated;
  final VoidCallback? onClose;

  @override
  ConsumerState<LoginAuthPanel> createState() => _LoginAuthPanelState();
}

class _LoginAuthPanelState extends ConsumerState<LoginAuthPanel> {
  final _phone = TextEditingController();
  final _password = TextEditingController();
  final _referral = TextEditingController();
  late PhoneCountry _country;
  bool _busy = false;
  late bool _signupMode;
  bool _hidePassword = true;
  bool? _suggestSignup;

  void _selectMode(bool signup) {
    setState(() {
      _signupMode = signup;
      _error = null;
      _suggestSignup = null;
    });
  }

  String? _error;

  @override
  void initState() {
    super.initState();
    _signupMode = widget.startInSignUp;
    _country = PhoneCountries.defaultCountry();
  }

  @override
  void dispose() {
    _phone.dispose();
    _password.dispose();
    _referral.dispose();
    super.dispose();
  }

  InputDecoration _field(String label, IconData icon) =>
      DesignAuth.fieldDecoration(label, icon: icon, dense: widget.compact);

  String get _phonePayload =>
      PhoneInput.apiPayload(_phone.text.trim(), _country);

  Future<void> _login() async {
    final l10n = ref.read(stringsProvider);
    final err = PhoneInput.validationMessage(
      _phone.text.trim(),
      _country,
      l10n,
    );
    if (err != null) {
      setState(() => _error = err);
      return;
    }
    if (_password.text.isEmpty) {
      setState(() => _error = l10n.enterPassword);
      return;
    }
    await _run(
      () => ref
          .read(sessionProvider.notifier)
          .login(_phonePayload, _password.text),
    );
  }

  Future<void> _signUp() async {
    final l10n = ref.read(stringsProvider);
    final err = PhoneInput.validationMessage(
      _phone.text.trim(),
      _country,
      l10n,
    );
    if (err != null) {
      setState(() => _error = err);
      return;
    }
    if (_password.text.length < 6) {
      setState(() => _error = l10n.passwordMin6);
      return;
    }
    final refCode = _referral.text.trim();
    if (refCode.isNotEmpty && !RegExp(r'^\d{6}$').hasMatch(refCode)) {
      setState(() => _error = l10n.referralCodeInvalid);
      return;
    }
    await _run(
      () => ref
          .read(sessionProvider.notifier)
          .register(_phonePayload, _password.text, referralCode: refCode),
    );
  }

  Future<void> _run(Future<void> Function() action) async {
    FocusManager.instance.primaryFocus?.unfocus();
    setState(() {
      _busy = true;
      _error = null;
      _suggestSignup = null;
    });
    try {
      await action();
      if (!mounted) return;
      ref
          .read(settingsProvider.notifier)
          .update((s) => s.copyWith(onboarded: true));
      if (kIsWeb) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          const SnackBar(
            content: Text(
              'To claim a joining bonus, sign in to this account in the Android APK. Claimed coins are available on Web and APK.',
            ),
          ),
        );
      }
      widget.onAuthenticated();
    } on ApiException catch (e) {
      if (mounted) {
        final t = ref.read(stringsProvider);
        setState(() {
          _error = switch (e.code) {
            'phone_taken' => t.accountExistsLogin,
            'account_not_found' => t.accountMissingSignup,
            _ => t.maybeApi(e.message),
          };
          _suggestSignup = switch (e.code) {
            'phone_taken' => false,
            'account_not_found' => true,
            _ => null,
          };
        });
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Widget _legalLink(String label, LegalDoc doc) => GestureDetector(
    onTap: () => Navigator.of(
      context,
    ).push(MaterialPageRoute<void>(builder: (_) => LegalScreen(doc: doc))),
    child: Text(
      label,
      style: AppText.label(
        widget.compact ? 13 : 26,
        color: AppColors.active,
        weight: FontWeight.w800,
      ),
    ),
  );

  @override
  Widget build(BuildContext context) {
    // read: avoid rebuild-on-keyboard MediaQuery churn in compact login dialog.
    final s = ref.read(stringsProvider);
    final compact = widget.compact;
    final titleSize = compact ? 18.0 : 54.0;
    final subSize = compact ? 12.0 : 27.0;
    final inputSize = compact ? 15.0 : 42.0;
    final btnH = compact ? 40.0 : DesignLayout.formButtonHeight + 28;
    final btnFont = compact ? 14.0 : 28.0;
    final errFont = compact ? 13.0 : 28.0;
    final padding = compact
        ? DesignAuth.loginPopupPadding
        : DesignAuth.loginPanelPadding;
    final radius = compact
        ? DesignAuth.loginPopupRadius
        : DesignAuth.loginPanelRadius;

    return Container(
      padding: padding,
      // The popup is a Pool City dialog sheet; the full page sits bare on
      // the page panel.
      decoration: compact
          ? BoxDecoration(
              gradient: const LinearGradient(
                begin: Alignment.topCenter,
                end: Alignment.bottomCenter,
                colors: [
                  Color(0xFF3A2A7A),
                  Color(0xFF2E2564),
                  Color(0xFF3A2A7A),
                ],
              ),
              borderRadius: BorderRadius.circular(radius),
              border: Border.all(color: const Color(0xFF8C7CE8), width: 2),
              boxShadow: const [
                BoxShadow(
                  color: Color(0xCC000000),
                  blurRadius: 24,
                  offset: Offset(0, 10),
                ),
              ],
            )
          : panelDecoration(radius: radius, borderWidth: 3, opacity: 1),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          if (widget.onClose != null)
            Row(
              children: [
                const SizedBox(width: 44),
                Expanded(
                  child: Text(
                    titleCase(s.signUpOrLogin),
                    textAlign: TextAlign.center,
                    style: pcText(titleSize + (compact ? 2 : 0)),
                  ),
                ),
                IconButton(
                  tooltip: MaterialLocalizations.of(context).closeButtonTooltip,
                  constraints: const BoxConstraints.tightFor(
                    width: 44,
                    height: 44,
                  ),
                  padding: EdgeInsets.zero,
                  onPressed: widget.onClose,
                  icon: const Icon(
                    Icons.close_rounded,
                    color: Colors.white,
                    size: 26,
                  ),
                ),
              ],
            )
          else
            Text(
              titleCase(s.signUpOrLogin),
              textAlign: compact ? TextAlign.center : TextAlign.start,
              style: pcText(titleSize + (compact ? 2 : 0)),
            ),
          if (!compact) ...[
            SizedBox(height: DesignSpacing.x3),
            Text(
              s.loginSubtitle(Env.hasBackend),
              style: TextStyle(
                fontFamily: DesignTypography.displayFont,
                fontSize: subSize,
                height: 1.35,
                color: AppColors.textDim,
              ),
            ),
          ],
          SizedBox(height: compact ? DesignSpacing.x2 : DesignSpacing.x6),
          SegmentedButton<bool>(
            segments: [
              ButtonSegment(value: false, label: Text(s.logIn)),
              ButtonSegment(value: true, label: Text(s.signUp)),
            ],
            selected: {_signupMode},
            showSelectedIcon: false,
            style: ButtonStyle(
              textStyle: WidgetStatePropertyAll(pcText(compact ? 15 : 28)),
              backgroundColor: WidgetStateProperty.resolveWith(
                (states) => states.contains(WidgetState.selected)
                    ? const Color(0xFF7345EE)
                    : const Color(0xFF171632),
              ),
              foregroundColor: const WidgetStatePropertyAll(Colors.white),
              minimumSize: WidgetStatePropertyAll(Size(0, compact ? 44 : 80)),
              side: const WidgetStatePropertyAll(
                BorderSide(color: Color(0xFF8174BA)),
              ),
            ),
            onSelectionChanged: _busy
                ? null
                : (mode) => _selectMode(mode.single),
          ),
          SizedBox(height: compact ? 10 : 20),
          InternationalPhoneField(
            controller: _phone,
            country: _country,
            dense: compact,
            onCountryChanged: (c) => setState(() => _country = c),
            style: TextStyle(
              fontFamily: 'sans-serif',
              fontSize: inputSize,
              color: AppColors.text,
            ),
            decoration: _field(s.fieldMobile, Icons.phone_android_rounded),
          ),
          SizedBox(height: compact ? DesignSpacing.x3 : DesignSpacing.x5),
          TextField(
            controller: _password,
            style: TextStyle(
              fontFamily: 'sans-serif',
              fontSize: inputSize,
              color: AppColors.text,
            ),
            obscureText: _hidePassword,
            textInputAction: _signupMode && Env.hasBackend
                ? TextInputAction.next
                : TextInputAction.done,
            onSubmitted: _busy || (_signupMode && Env.hasBackend)
                ? null
                : (_) => _signupMode ? _signUp() : _login(),
            decoration: _field(s.fieldPassword, Icons.lock_rounded).copyWith(
              suffixIcon: IconButton(
                tooltip: _hidePassword
                    ? (Localizations.localeOf(context).languageCode == 'bn'
                          ? '????????? ?????'
                          : 'Show password')
                    : (Localizations.localeOf(context).languageCode == 'bn'
                          ? '????????? ?????'
                          : 'Hide password'),
                onPressed: () => setState(() => _hidePassword = !_hidePassword),
                icon: Icon(
                  _hidePassword ? Icons.visibility_off : Icons.visibility,
                ),
              ),
            ),
          ),
          if (Env.hasBackend && _signupMode) ...[
            SizedBox(height: compact ? DesignSpacing.x3 : DesignSpacing.x5),
            TextField(
              controller: _referral,
              onSubmitted: _busy ? null : (_) => _signUp(),
              style: TextStyle(
                fontFamily: 'sans-serif',
                fontSize: inputSize,
                color: AppColors.text,
              ),
              maxLength: 6,
              keyboardType: TextInputType.number,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              decoration: _field(
                s.signupReferralHint,
                Icons.card_giftcard_rounded,
              ),
            ),
          ],
          if (compact) ...[
            const SizedBox(height: 7),
            Container(
              padding: const EdgeInsets.only(top: 8),
              decoration: const BoxDecoration(
                border: Border(top: BorderSide(color: Color(0x4D9C8BEE))),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (Env.hasBackend)
                    Align(
                      alignment: Alignment.centerRight,
                      child: TextButton(
                        style: TextButton.styleFrom(
                          minimumSize: const Size(0, 34),
                          padding: const EdgeInsets.symmetric(horizontal: 6),
                          tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                          visualDensity: VisualDensity.compact,
                        ),
                        onPressed: _busy
                            ? null
                            : () => Navigator.of(context).push(
                                MaterialPageRoute<void>(
                                  builder: (_) => ForgotPasswordScreen(
                                    initialPhoneLocal: _phone.text.trim(),
                                  ),
                                ),
                              ),
                        child: Text(
                          s.forgotPassword,
                          style: AppText.label(
                            13,
                            color: const Color(0xFFD8B5FF),
                          ),
                        ),
                      ),
                    ),
                  const SizedBox(height: 5),
                  Row(
                    children: [
                      Expanded(
                        child: PcButton(
                          label: s.logIn,
                          style: _signupMode
                              ? PcButtonStyle.gray
                              : PcButtonStyle.gold,
                          height: compact ? 44 : btnH + 4,
                          fontSize: compact ? 15 : btnFont + 3,
                          onPressed: _busy
                              ? null
                              : _signupMode
                              ? () => _selectMode(false)
                              : _login,
                        ),
                      ),
                      SizedBox(width: compact ? 10 : DesignSpacing.x3),
                      Expanded(
                        child: PcButton(
                          label: s.signUp,
                          style: _signupMode
                              ? PcButtonStyle.blue
                              : PcButtonStyle.gray,
                          height: compact ? 44 : btnH + 4,
                          fontSize: compact ? 15 : btnFont + 3,
                          onPressed: _busy
                              ? null
                              : _signupMode
                              ? _signUp
                              : () => _selectMode(true),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
          ] else ...[
            SizedBox(height: DesignSpacing.x6),
            if (Env.hasBackend)
              Align(
                alignment: Alignment.centerRight,
                child: TextButton(
                  onPressed: _busy
                      ? null
                      : () => Navigator.of(context).push(
                          MaterialPageRoute<void>(
                            builder: (_) => ForgotPasswordScreen(
                              initialPhoneLocal: _phone.text.trim(),
                            ),
                          ),
                        ),
                  child: Text(
                    s.forgotPassword,
                    style: AppText.label(30, color: const Color(0xFFD1A1FF)),
                  ),
                ),
              ),
            Row(
              children: [
                Expanded(
                  child: PcButton(
                    label: s.logIn,
                    style: PcButtonStyle.gold,
                    height: btnH + 4,
                    fontSize: btnFont + 3,
                    onPressed: _busy
                        ? null
                        : _signupMode
                        ? () => _selectMode(false)
                        : _login,
                  ),
                ),
                const SizedBox(width: DesignSpacing.x3),
                Expanded(
                  child: PcButton(
                    label: s.signUp,
                    style: PcButtonStyle.blue,
                    height: btnH + 4,
                    fontSize: btnFont + 3,
                    onPressed: _busy
                        ? null
                        : _signupMode
                        ? _signUp
                        : () => _selectMode(true),
                  ),
                ),
              ],
            ),
          ],
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: DesignSpacing.x2),
              child: Text(
                _error!,
                style: TextStyle(
                  fontFamily: DesignTypography.displayFont,
                  fontSize: errFont,
                  color: AppColors.danger,
                ),
              ),
            ),
          if (_suggestSignup != null)
            TextButton(
              onPressed: _busy ? null : () => _selectMode(_suggestSignup!),
              child: Text(_suggestSignup! ? s.signUp : s.logIn),
            ),
          SizedBox(height: compact ? 10 : DesignSpacing.x4),
          Wrap(
            spacing: 8,
            runSpacing: 4,
            alignment: WrapAlignment.center,
            children: [
              _legalLink(s.privacy, LegalDoc.privacy),
              Text(
                '·',
                style: AppText.label(
                  compact ? 12 : 24,
                  color: AppColors.textDim,
                ),
              ),
              _legalLink(s.terms, LegalDoc.terms),
              Text(
                '·',
                style: AppText.label(
                  compact ? 12 : 24,
                  color: AppColors.textDim,
                ),
              ),
              _legalLink(s.conditions, LegalDoc.conditions),
            ],
          ),
        ],
      ),
    );
  }
}
