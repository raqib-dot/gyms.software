package com.gymsoftware.kioskwebview;

import java.util.Locale;
import java.util.regex.Pattern;

public final class RelayUnlockDecision {

    private static final Pattern CHECK_IN_UNLOCK_PATH = Pattern.compile(
            "(^|/)api/kiosk/[^/]+/check-in/(pin|fingerprint)(\\?|$)"
    );

    private RelayUnlockDecision() {}

    public static boolean shouldTrigger(String requestUrl, String method, int statusCode, String responseBody) {
        if (requestUrl == null || method == null || responseBody == null) {
            return false;
        }

        if (!"POST".equals(method.trim().toUpperCase(Locale.US))) {
            return false;
        }

        if (statusCode < 200 || statusCode >= 300) {
            return false;
        }

        String url = requestUrl.trim();
        if (!CHECK_IN_UNLOCK_PATH.matcher(url).find()) {
            return false;
        }

        return hasTopLevelSuccess(responseBody);
    }

    private static boolean hasTopLevelSuccess(String responseBody) {
        String body = responseBody == null ? "" : responseBody.trim();
        int depth = 0;

        for (int i = 0; i < body.length(); i++) {
            char c = body.charAt(i);

            if (c == '{') {
                depth++;
                continue;
            }

            if (c == '}') {
                depth = Math.max(0, depth - 1);
                continue;
            }

            if (c != '"') {
                continue;
            }

            int keyEnd = findStringEnd(body, i + 1);
            if (keyEnd < 0) {
                return false;
            }

            if (depth == 1 && "success".equals(body.substring(i + 1, keyEnd))) {
                int valueStart = skipWhitespace(body, keyEnd + 1);
                if (valueStart >= body.length() || body.charAt(valueStart) != ':') {
                    return false;
                }

                valueStart = skipWhitespace(body, valueStart + 1);
                return startsWithLiteral(body, valueStart, "true");
            }

            i = keyEnd;
        }

        return false;
    }

    private static int findStringEnd(String value, int start) {
        boolean escaped = false;
        for (int i = start; i < value.length(); i++) {
            char c = value.charAt(i);
            if (escaped) {
                escaped = false;
                continue;
            }

            if (c == '\\') {
                escaped = true;
                continue;
            }

            if (c == '"') {
                return i;
            }
        }

        return -1;
    }

    private static int skipWhitespace(String value, int start) {
        int i = start;
        while (i < value.length() && Character.isWhitespace(value.charAt(i))) {
            i++;
        }
        return i;
    }

    private static boolean startsWithLiteral(String value, int start, String literal) {
        if (start < 0 || start + literal.length() > value.length()) {
            return false;
        }

        return value.regionMatches(start, literal, 0, literal.length());
    }
}
