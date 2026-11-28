package com.gymsoftware.kioskwebview;

public final class KioskRelayScript {

    private KioskRelayScript() {}

    public static String build(String terminalId) {
        return "(function(){"
                + "if(window.__gymKioskRelayFetchInstalled){return;}"
                + "window.__gymKioskRelayFetchInstalled=true;"
                + "var terminalId=\"" + escapeJs(terminalId) + "\";"
                + "var originalFetch=window.fetch;"
                + "if(!originalFetch){return;}"
                + "function requestUrl(input){try{return typeof input==='string'?input:(input&&input.url?input.url:'');}catch(e){return '';}}"
                + "function requestMethod(input,init){try{return String((init&&init.method)||(input&&input.method)||'GET');}catch(e){return 'GET';}}"
                + "function isKioskApi(url){return typeof url==='string'&&url.indexOf('/api/kiosk/')!==-1;}"
                + "function isUnlockEndpoint(url){return isKioskApi(url)&&/\\/check-in\\/(pin|fingerprint)(\\?|$)/.test(url);}"
                + "window.fetch=function(input,init){"
                + "var url=requestUrl(input);"
                + "var method=requestMethod(input,init);"
                + "var nextInit=init||{};"
                + "try{"
                + "if(terminalId&&isKioskApi(url)){"
                + "var headers=new Headers(nextInit.headers||{});"
                + "if(!headers.has('X-Terminal-Id')){headers.set('X-Terminal-Id',terminalId);}"
                + "nextInit=Object.assign({},nextInit,{headers:headers});"
                + "}"
                + "}catch(e){}"
                + "return originalFetch.call(this,input,nextInit).then(function(response){"
                + "try{"
                + "var responseUrl=(response&&response.url)?response.url:url;"
                + "if(isUnlockEndpoint(responseUrl)&&window.GymKioskRelay){"
                + "response.clone().text().then(function(body){"
                + "try{window.GymKioskRelay.onKioskResponse(responseUrl,method,response.status||0,body||'');}catch(e){}"
                + "});"
                + "}"
                + "}catch(e){}"
                + "return response;"
                + "});"
                + "};"
                + "})();";
    }

    private static String escapeJs(String value) {
        String safe = value == null ? "" : value;
        return safe
                .replace("\\", "\\\\")
                .replace("\"", "\\\"")
                .replace("\n", "\\n")
                .replace("\r", "\\r");
    }
}
