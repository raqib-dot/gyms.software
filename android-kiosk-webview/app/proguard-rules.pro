# Keep DigitalPersona classes (SDK is delivered as AAR)
-keep class com.digitalpersona.** { *; }
-keep class com.digitalpersona.uareu.** { *; }

# Keep Javascript interface
-keepclassmembers class * {
    @android.webkit.JavascriptInterface <methods>;
}
