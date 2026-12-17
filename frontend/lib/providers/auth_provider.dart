import '../core/token_store.dart';
import 'dart:convert';
import 'package:firebase_auth/firebase_auth.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../core/api_client.dart';
import '../firebase_options.dart';

final authProvider = StateNotifierProvider<AuthNotifier, AuthState>((ref) {
  return AuthNotifier();
});

class AuthState {
  final bool isAuthenticated;
  /// Browsing without an account; the phone number is verified (OTP) at checkout.
  final bool isGuest;
  final String? token;
  final Map<String, dynamic>? user;

  AuthState({
    this.isAuthenticated = false,
    this.isGuest = false,
    this.token,
    this.user,
  });

  AuthState copyWith({
    bool? isAuthenticated,
    bool? isGuest,
    String? token,
    Map<String, dynamic>? user,
  }) {
    return AuthState(
      isAuthenticated: isAuthenticated ?? this.isAuthenticated,
      isGuest: isGuest ?? this.isGuest,
      token: token ?? this.token,
      user: user ?? this.user,
    );
  }
}

class AuthNotifier extends StateNotifier<AuthState> {
  AuthNotifier() : super(AuthState()) {
    _loadAuth();
  }

  Future<void> _loadAuth() async {
    final prefs = await SharedPreferences.getInstance();
    final token = await TokenStore.read();
    final userDataStr = prefs.getString('user_data');
    
    Map<String, dynamic>? user;
    if (userDataStr != null) {
      try {
        user = jsonDecode(userDataStr);
      } catch (_) {}
    }
    
    if (token != null) {
      ApiClient.setAuthToken(token);
      state = state.copyWith(
        isAuthenticated: true, 
        token: token,
        user: user,
      );
    } else if (prefs.getBool('guest_mode') == true) {
      state = state.copyWith(isGuest: true);
    }
  }

  Future<void> continueAsGuest() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool('guest_mode', true);
    state = state.copyWith(isGuest: true);
  }

  Future<void> login(String token, Map<String, dynamic> user) async {
    final prefs = await SharedPreferences.getInstance();
    await TokenStore.write(token);
    await prefs.setString('user_data', jsonEncode(user));
    await prefs.remove('guest_mode');
    ApiClient.setAuthToken(token);
    state = state.copyWith(isAuthenticated: true, isGuest: false, token: token, user: user);
  }

  Future<void> logout() async {
    if (DefaultFirebaseOptions.isSupportedOnCurrentPlatform) {
      try {
        await FirebaseAuth.instance.signOut();
      } catch (_) {}
    }
    final prefs = await SharedPreferences.getInstance();
    await TokenStore.clear();
    await prefs.remove('user_data');
    ApiClient.setAuthToken(null);
    state = AuthState();
  }

  Future<bool> deleteAccount() async {
    try {
      final res = await ApiClient.instance.delete('/customer/account');
      if (res.data != null && res.data['success'] == true) {
        await logout();
        return true;
      }
    } catch (_) {}
    return false;
  }
}
