{
  "variables": {
    "dp_sdk_include": "C:/Program Files/DigitalPersona/U.are.U SDK/Include",
    "dp_sdk_lib": "C:/Program Files/DigitalPersona/U.are.U SDK/Windows/Lib/x64"
  },
  "targets": [
    {
      "target_name": "dpudd-addon",
      "sources": [ "native/dpudd_addon.cc" ],
      "include_dirs": [
        "<(dp_sdk_include)",
        "<!@(node -p \"require('node-addon-api').include\")"
      ],
      "defines": [
        "NAPI_DISABLE_CPP_EXCEPTIONS"
      ],
      "dependencies": [
        "<!(node -p \"require('node-addon-api').gyp\")"
      ],
      "libraries": [
        "<(dp_sdk_lib)/dpfpdd.lib",
        "<(dp_sdk_lib)/dpfj.lib"
      ],
      "cflags!": [ "-fno-exceptions" ],
      "cflags_cc!": [ "-fno-exceptions" ],
      "msvs_settings": {
        "VCCLCompilerTool": {
          "ExceptionHandling": 0,
          "AdditionalOptions": [ "/std:c++17" ]
        }
      }
    }
  ]
}
