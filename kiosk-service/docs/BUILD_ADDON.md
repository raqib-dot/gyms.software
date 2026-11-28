# Building the Native Addon (dpudd-addon.node)

The fingerprint component of the kiosk service needs a native C++ addon (`native/dpudd_addon.cc`) built against the DigitalPersona SDK. The relay gateway does not use it.

## Quick Build

Open **Command Prompt** (cmd.exe) or **PowerShell with elevated privileges** and run:

```cmd
cd /d C:\path\to\gym-software\kiosk-service
node node_modules\node-gyp\bin\node-gyp.js rebuild
```

Or using npm:

```cmd
cd /d C:\path\to\gym-software\kiosk-service
npm run build:addon
```

## Prerequisites

1. **Node.js** installed (v16 or higher)
2. **DigitalPersona SDK** installed at `C:\Program Files\DigitalPersona\`
3. **Windows Build Tools** (Visual Studio 2017 or later)

## Troubleshooting PowerShell Execution Policy

If you get "cannot be loaded. The file is not digitally signed" error:

### Option 1: Use Command Prompt (cmd.exe) instead
Command Prompt doesn't have execution policy restrictions.

### Option 2: Temporarily bypass execution policy
Open PowerShell **as Administrator** and run:

```powershell
Set-ExecutionPolicy -ExecutionPolicy RemoteSigned -Scope CurrentUser
```

Then try the build again.

### Option 3: Run node-gyp directly via node.exe

```cmd
cd /d C:\path\to\gym-software\kiosk-service
node node_modules\node-gyp\bin\node-gyp.js rebuild
```

## Verifying the Build

After successful build, you should see:
- `kiosk-service/build/Release/dpudd-addon.node`

Test it:

```cmd
node -e "console.log(require('./build/Release/dpudd-addon.node'))"
```

You should see exported functions: `initialize`, `captureFmd`, `verifyFmd`, `shutdown`

## Common Build Errors

### "Cannot find module 'node-gyp'"

Install node-gyp globally:

```cmd
npm install -g node-gyp
```

### "MSB8036: The Windows SDK version was not found"

Install Windows Build Tools:

```cmd
npm install --global --production windows-build-tools
```

Or install Visual Studio 2017 or later with C++ build tools.

### "dpfpdd.lib not found" or "dpfj.lib not found"

Verify the DigitalPersona SDK is installed at:
- `C:\Program Files\DigitalPersona\U.are.U SDK\`

If installed elsewhere, update the paths in `binding.gyp`:

```json
"variables": {
  "dp_sdk_include": "C:/YourPath/DigitalPersona/U.are.U SDK/Include",
  "dp_sdk_lib": "C:/YourPath/DigitalPersona/U.are.U SDK/Windows/Lib/x64"
}
```
