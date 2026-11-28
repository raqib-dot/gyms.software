# Fingerprint Scanner - Quick Start Guide

## Your Situation

✅ **USB fingerprint scanner connected to local computer**  
✅ **Gym software running on live/remote server**  
✅ **Accessing software through web browser**

## The Problem

The scanner is on your local computer, but the software is on a remote server. They need to communicate!

## The Solution

We've created a **browser bridge** that connects:
- Your **local** USB scanner (via WebSocket)
- Your **remote** server (via HTTP API)

## Quick Start (5 Steps)

### 1️⃣ Find Your Computer's IP Address

```powershell
ipconfig
```

Look for "IPv4 Address" (e.g., `192.168.1.100`)  
**Write this down!**

### 2️⃣ Configure Local Service

```bash
cd kiosk-service
copy .env.example .env
```

Edit `.env`:
```env
FINGERPRINT_SERVICE_HOST=0.0.0.0
FINGERPRINT_SERVICE_PORT=8765
FINGERPRINT_ENGINE_API_KEY=<a shared secret>
```

### 3️⃣ Open Firewall Port

Run PowerShell **as Administrator**:

```powershell
New-NetFirewallRule -DisplayName "Fingerprint Service" -Direction Inbound -LocalPort 8765 -Protocol TCP -Action Allow
```

### 4️⃣ Start the Service

```bash
cd kiosk-service
npm start
```

Keep this running! You should see:
```
Fingerprint service started on ws://0.0.0.0:8765
```

### 5️⃣ Configure Remote Server

On your **live server**, edit `.env`:

```env
# Replace with YOUR IP from Step 1
KIOSK_FINGERPRINT_WS_URL=ws://192.168.1.100:8765

# Leave blank to use local matching
BIOMETRIC_URL=
BIOMETRIC_API_KEY=
```

## Test It

1. Open your gym software in a browser:
```
https://your-gym-software.com/kiosk/1
```

2. Press **F12** to open Developer Console

3. Look for:
```
✓ Connected to local fingerprint service
Scanner ready: true
```

4. Click "Scan Fingerprint" and test!

## Files Created

| File | Purpose |
|------|---------|
| [`public/js/fingerprint-bridge.js`](public/js/fingerprint-bridge.js) | Browser bridge that connects local scanner to remote server |
| [`kiosk-service/.env.example`](kiosk-service/.env.example) | Configuration template for the local service |
| [`kiosk-service/scripts/start-local-bridge.bat`](kiosk-service/scripts/start-local-bridge.bat) | Easy start script with IP detection |
| [`resources/views/kiosk/check-in-example.blade.php`](resources/views/kiosk/check-in-example.blade.php) | Example kiosk page using the bridge |
| [`FINGERPRINT-REMOTE-SETUP.md`](FINGERPRINT-REMOTE-SETUP.md) | Complete setup guide with troubleshooting |
| [`kiosk-service/docs/REMOTE-DEPLOYMENT.md`](kiosk-service/docs/REMOTE-DEPLOYMENT.md) | Detailed deployment guide |

## How It Works

```
┌─────────────────┐
│  Your Browser   │  ← Runs the JavaScript bridge
│  (Any device)   │
└────────┬────────┘
         │
    ┌────┴────────────────────────────┐
    │                                 │
    ↓                                 ↓
┌──────────────┐            ┌──────────────────┐
│ Local PC     │            │  Live Server     │
│ (Your PC)    │            │  (Remote)        │
├──────────────┤            ├──────────────────┤
│ USB Scanner  │            │ Laravel App      │
│      ↕       │            │ Database         │
│ Kiosk        │            │ Check-ins        │
│ Service      │            │ Members          │
│ Port: 8765   │            │                  │
└──────────────┘            └──────────────────┘
```

**What happens during check-in:**
1. User clicks "Scan Fingerprint"
2. Browser → Local service: "Capture fingerprint!"
3. Local service captures from USB scanner
4. Browser ← Local service: Returns fingerprint template
5. Browser → Remote server: "Check-in with this fingerprint"
6. Remote server verifies against database
7. Browser ← Remote server: "Check-in successful!"

## Using in Your Kiosk

Add the bridge to your kiosk page:

```html
<!-- Include the bridge -->
<script src="{{ asset('js/fingerprint-bridge.js') }}"></script>

<script>
    // Initialize
    const bridge = new FingerprintBridge({
        localWsUrl: '{{ config('kiosk.fingerprint_ws_url') }}',
        remoteServerUrl: window.location.origin
    });

    // Connect
    await bridge.connect();

    // Check in
    const result = await bridge.checkInByFingerprint(gymId);
</script>
```

See [`resources/views/kiosk/check-in-example.blade.php`](resources/views/kiosk/check-in-example.blade.php) for a complete example.

## Common Issues

### ❌ "Failed to connect"

**Fix:** Check firewall allows port 8765
```powershell
New-NetFirewallRule -DisplayName "Fingerprint Service" -Direction Inbound -LocalPort 8765 -Protocol TCP -Action Allow
```

### ❌ "Scanner not ready"

**Fix:** Make sure:
- USB scanner is plugged in
- DigitalPersona drivers are installed
- Service shows "✓ dpudd-addon loaded"

### ❌ "Mixed content" error (HTTPS site)

**Fix:** Your remote server uses HTTPS but WebSocket is HTTP (ws://)

**Options:**
1. Use WSS (secure WebSocket) - requires SSL setup
2. Allow insecure content (for testing): Click shield icon in address bar
3. Serve kiosk pages via HTTP (if on secure network)

### ❌ IP keeps changing

**Fix:** Set a static IP address:
1. Network Settings → Change adapter
2. IPv4 Properties → Use the following IP
3. Enter your current IP (e.g., 192.168.1.100)

## Auto-Start on Boot

For production kiosks:

1. Open **Task Scheduler**
2. Create Task:
   - Name: `Fingerprint Service`
   - Trigger: **At startup** (30 sec delay)
   - Action: Run `kiosk-service\scripts\start-kiosk-service.bat`
   - Settings: Restart on failure

See [FINGERPRINT-REMOTE-SETUP.md](FINGERPRINT-REMOTE-SETUP.md) for detailed instructions.

## Security Notes

✅ **Firewall:** Only allow port 8765 from trusted IPs  
✅ **Network:** Keep kiosks on isolated VLAN if possible  
✅ **VPN:** Use VPN for remote locations  
✅ **No Internet:** Service doesn't need internet access  

## Next Steps

1. ✅ Follow the 5 steps above
2. ✅ Test the connection
3. ✅ Update your existing kiosk views to use the bridge
4. ✅ Set up auto-start
5. ✅ Test with real members

## Need Help?

Check these docs:
- **Full Setup Guide:** [`FINGERPRINT-REMOTE-SETUP.md`](FINGERPRINT-REMOTE-SETUP.md)
- **Deployment Guide:** [`kiosk-service/docs/REMOTE-DEPLOYMENT.md`](kiosk-service/docs/REMOTE-DEPLOYMENT.md)  
- **Driver Setup:** [`kiosk-service/README.md`](kiosk-service/README.md)
- **Build Instructions:** [`kiosk-service/docs/BUILD_ADDON.md`](kiosk-service/docs/BUILD_ADDON.md)
- **Zero-touch kiosk installer:** [`KS-Auto/KioskServiceDeployer/README.md`](KS-Auto/KioskServiceDeployer/README.md)

## Summary

| Step | What | Where | Command |
|------|------|-------|---------|
| 1 | Find IP | Local PC | `ipconfig` |
| 2 | Configure | Local PC | Edit `.env` |
| 3 | Firewall | Local PC | Run PowerShell rule |
| 4 | Start Service | Local PC | `npm start` |
| 5 | Configure | Remote Server | Edit `.env` |
| 6 | Test | Browser | Open kiosk page |

That's it! Your USB fingerprint scanner can now work with your remote server! 🎉
