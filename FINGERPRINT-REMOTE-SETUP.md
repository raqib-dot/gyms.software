# Fingerprint Scanner Remote Deployment Setup

## Problem Statement

Your fingerprint machine is connected via USB to your **local computer**, but your actual gym software is deployed on a **live server** that you access through a **web browser**. The fingerprint service cannot listen on the server - it needs to listen on your local computer where the USB device is connected.

## Solution Overview

This solution uses a **browser-based bridge** architecture:

1. **Local Fingerprint Service** - Runs on your computer with the USB scanner
2. **Browser Bridge** - JavaScript running in your browser that connects to both:
   - Local WebSocket (for fingerprint capture from USB device)
   - Remote Server (for verification and check-in)

```
┌─────────────────────────────────────────────────────────────┐
│                      Your Browser                           │
│  ┌────────────────────────────────────────────────────┐    │
│  │         Fingerprint Bridge (JavaScript)             │    │
│  │                                                      │    │
│  │  Connects to:                                       │    │
│  │  1. Local WebSocket  → Capture fingerprints        │    │
│  │  2. Remote Server    → Send for verification       │    │
│  └────────────────────────────────────────────────────┘    │
└─────────────────────────────────────────────────────────────┘
           ↓                                    ↓
    ┌──────────────┐                  ┌──────────────────┐
    │ Local PC     │                  │  Live Server     │
    │ (Your PC)    │                  │  (Remote)        │
    ├──────────────┤                  ├──────────────────┤
    │ USB Scanner  │                  │ Laravel App      │
    │      ↕       │                  │ MySQL Database   │
    │ Fingerprint  │                  │ BiometricService │
    │ Service      │                  │                  │
    │ (WebSocket)  │                  │                  │
    │ Port: 8765   │                  │                  │
    └──────────────┘                  └──────────────────┘
```

## Step-by-Step Setup Guide

### Step 1: Configure Local Fingerprint Service

1. On your **local computer** (where the USB scanner is connected), open a terminal/command prompt:

```bash
cd kiosk-service
```

2. Create a `.env` file from the example:

```bash
# Windows
copy .env.local-bridge-example .env

# Linux/Mac
cp .env.local-bridge-example .env
```

3. Edit the `.env` file:

```env
# Allow connections from network (not just localhost)
FINGERPRINT_SERVICE_HOST=0.0.0.0
FINGERPRINT_SERVICE_PORT=8765

# Disable simulation in production
FINGERPRINT_SERVICE_SIMULATION=false
```

**Important:** `0.0.0.0` allows the service to accept connections from other devices on your network.

### Step 2: Find Your Local Computer's IP Address

You need to know the IP address of the computer running the fingerprint service.

**Windows:**
```powershell
ipconfig
```
Look for "IPv4 Address" under your active network adapter (e.g., `192.168.1.100`)

**Mac/Linux:**
```bash
ifconfig
# or
ip addr show
```

**Important Notes:**
- Use your **local network IP** (looks like `192.168.x.x` or `10.x.x.x`)
- Do **NOT** use `127.0.0.1` or `localhost` (these only work on the same computer)
- Write down this IP - you'll need it in Step 4

### Step 3: Configure Windows Firewall

The firewall needs to allow incoming connections on port 8765.

**Option A: Windows Firewall GUI**

1. Press `Win + R`, type `wf.msc`, press Enter
2. Click "Inbound Rules" → "New Rule..."
3. Rule Type: **Port**
4. Protocol: **TCP**, Specific ports: **8765**
5. Action: **Allow the connection**
6. Profile: Check all (Domain, Private, Public)
7. Name: `Fingerprint Service`

**Option B: PowerShell (Run as Administrator)**

```powershell
New-NetFirewallRule -DisplayName "Fingerprint Service" -Direction Inbound -LocalPort 8765 -Protocol TCP -Action Allow
```

### Step 4: Start the Fingerprint Service

On your local computer:

```bash
cd kiosk-service
npm start
```

You should see:
```
Fingerprint service started on ws://0.0.0.0:8765
Waiting for URU 4500 scanner connections...
```

Keep this terminal window open. The service must remain running.

### Step 5: Configure Your Live Server

On your **live/remote server**, update the Laravel `.env` file:

```env
# Replace 192.168.1.100 with YOUR local computer's IP from Step 2
KIOSK_FINGERPRINT_WS_URL=ws://192.168.1.100:8765

# Enable remote bridge mode
KIOSK_USE_REMOTE_BRIDGE=true

# Keep BiometricService in local mode (not using external API)
BIOMETRIC_URL=
BIOMETRIC_API_KEY=
```

**Important:** Replace `192.168.1.100` with your actual local computer's IP address!

### Step 6: Test the Connection

1. Access your kiosk from a browser:
```
https://your-gym-software.com/kiosk/1
```

2. Open the browser's Developer Console (Press `F12`)

3. Look for these messages:
```
✓ Connected to local fingerprint service
Scanner ready: true
```

4. If you see **errors**, see the Troubleshooting section below.

### Step 7: Test Fingerprint Check-In

1. Click the "Scan Fingerprint to Check In" button
2. Place your finger on the scanner
3. The browser should:
   - Capture the fingerprint locally
   - Send it to the remote server for verification
   - Display the check-in result

## Troubleshooting

### Error: "Failed to connect to local fingerprint service"

**Possible Causes & Solutions:**

1. **Firewall blocking connections**
   - Verify firewall rule was created (see Step 3)
   - Try temporarily disabling Windows Firewall to test
   - Check antivirus software isn't blocking port 8765

2. **Wrong IP address in configuration**
   - Double-check the IP address in `KIOSK_FINGERPRINT_WS_URL`
   - Make sure it's your **local network** IP (192.168.x.x), not 127.0.0.1
   - Verify the IP hasn't changed (see Step 8 for static IP)

3. **Service not running**
   - Check the terminal where you ran `npm start`
   - Look for "Fingerprint service started" message
   - Verify the service didn't crash

4. **Port already in use**
   - Check if another service is using port 8765:
   ```powershell
   netstat -ano | findstr :8765
   ```
   - If port is used, either:
     - Stop the other service, or
     - Change port in `.env` and Laravel config

5. **Network issues**
   - Ensure your local computer and the device you're browsing from are on the same network
   - Try pinging your local computer:
   ```bash
   ping 192.168.1.100
   ```
   - Check router settings allow device-to-device communication

### Error: "WebSocket connection refused"

**Solution:**

Verify the service is bound to `0.0.0.0` and not `127.0.0.1`:

```bash
# Check kiosk-service/.env
FINGERPRINT_SERVICE_HOST=0.0.0.0
```

Then restart the service:
```bash
# Stop with Ctrl+C
npm start
```

### Error: "Scanner not ready"

**Possible Causes:**

1. **USB scanner not connected**
   - Check USB connection
   - Try different USB port
   - Check Device Manager (Windows)

2. **Driver issues**
   - Install/reinstall DigitalPersona drivers
   - See `kiosk-service/README.md` for driver details

3. **Hardware failure**
   - Test scanner with manufacturer's software
   - Check scanner LED indicator

### HTTPS Site with WS (Mixed Content) Error

If your live server uses HTTPS (`https://your-gym-software.com`), browsers will block `ws://` connections (mixed content).

**Solutions:**

1. **Use WSS (Secure WebSocket) - Recommended for Production**
   - Set up SSL certificate for local service
   - Change to `wss://` instead of `ws://`
   - See advanced SSL configuration section

2. **Allow Insecure Content (Development/Testing Only)**
   - Chrome: Click shield icon in address bar → "Load unsafe scripts"
   - Firefox: Click shield icon → "Disable protection"
   - **Warning:** Not suitable for production

3. **Use HTTP for Kiosk (If Possible)**
   - Serve kiosk pages via HTTP instead of HTTPS
   - Keep member/admin pages on HTTPS
   - Only viable if kiosk is on secure local network

## Step 8: Set Up Auto-Start (Recommended for Production)

### Configure Static IP Address

To prevent your computer's IP from changing:

1. Open **Network & Internet Settings**
2. Click **Change adapter options**
3. Right-click your network adapter → **Properties**
4. Select **Internet Protocol Version 4 (TCP/IPv4)** → **Properties**
5. Select **Use the following IP address:**
   - IP address: `192.168.1.100` (use the IP from Step 2)
   - Subnet mask: `255.255.255.0`
   - Default gateway: Your router's IP (usually `192.168.1.1`)
   - DNS: `8.8.8.8` and `8.8.4.4` (Google DNS)

### Auto-Start with Task Scheduler

1. Open **Task Scheduler** (search in Start menu)
2. Click **Create Task...**

**General Tab:**
- Name: `Fingerprint Service`
- Description: `Auto-start fingerprint scanner service for gym kiosk`
- Check: **Run whether user is logged on or not**
- Check: **Run with highest privileges**

**Triggers Tab:**
- Click **New...**
- Begin the task: **At startup**
- Delay task for: **30 seconds** (gives system time to initialize)

**Actions Tab:**
- Click **New...**
- Action: **Start a program**
- Program/script: `cmd.exe`
- Add arguments:
```
/c "C:\path\to\gym-software\kiosk-service\scripts\start-kiosk-service.bat"
```
(Replace `C:\path\to\gym-software` with your actual path)
- Start in: `C:\path\to\gym-software\kiosk-service`

**Settings Tab:**
- **If the task is already running:** *Do not start a new instance*
- **If the task fails, restart every:** *1 minute*
- **Attempt to restart up to:** *999 times*
- Uncheck: **Stop the task if it runs longer than**

3. Click **OK** and enter your Windows password if prompted

4. Test by restarting your computer

### Verify Auto-Start

After restarting:

1. Open Task Manager (Ctrl+Shift+Esc)
2. Find `node.exe` in the process list
3. Or check Task Scheduler → Task Scheduler Library → see "Running" status

## Multi-Kiosk Setup

If you have multiple kiosks with scanners:

### Option A: One Service Per Kiosk (Recommended)

Each kiosk computer runs its own fingerprint service:

```
Kiosk 1: ws://192.168.1.100:8765
Kiosk 2: ws://192.168.1.101:8765
Kiosk 3: ws://192.168.1.102:8765
```

Configure each kiosk to connect to its own local service.

### Option B: Detect Local Service Automatically

Create a `.env.kiosk` file on each kiosk machine:

```env
KIOSK_FINGERPRINT_WS_URL=ws://localhost:8765
```

This works if each kiosk runs the service locally.

## Security Considerations

### Recommended Security Practices

1. **Isolate Kiosk Network**
   - Keep kiosks on separate VLAN
   - Restrict network access

2. **Firewall Rules**
   - Only allow WebSocket port from kiosk IPs
   - Block all other incoming traffic

3. **No Internet Access Needed**
   - Fingerprint service doesn't need internet
   - Only needs local network access

4. **VPN Option**
   - Use VPN if kiosk is at remote location
   - Secure connection to main network

### Advanced: WebSocket Authentication

For additional security, you can add authentication to the WebSocket connection:

```javascript
// In fingerprint-bridge.js, modify the connect method:
const ws = new WebSocket(this.localWsUrl, {
    headers: {
        'Authorization': 'Bearer YOUR_TOKEN_HERE'
    }
});
```

Then modify `kiosk-service/src/fingerprint/websocket.mjs` to validate the token.

## Testing Checklist

- [ ] Fingerprint service starts without errors
- [ ] Firewall allows port 8765
- [ ] Browser connects to WebSocket (`ws://192.168.x.x:8765`)
- [ ] Scanner status shows "Ready"
- [ ] Fingerprint capture works
- [ ] Check-in completes successfully
- [ ] Service auto-starts on reboot
- [ ] Multiple check-ins work correctly

## Common Questions

**Q: Do I need to add the fingerprint bridge to every page?**

A: Only add it to pages that need fingerprint functionality (kiosk check-in, member registration).

**Q: Can I use this setup over the internet?**

A: Not recommended for security reasons. The WebSocket connection should stay on your local network. If you need remote access, use a VPN.

**Q: What if my IP address keeps changing?**

A: Set a static IP address (see Step 8) or configure your router to assign a permanent IP (DHCP reservation).

**Q: Can multiple browsers connect to the same fingerprint service?**

A: Yes, the WebSocket server supports multiple concurrent connections.

**Q: Does this work on Mac/Linux?**

A: The Node.js service works on all platforms, but the URU 4500 drivers are Windows-only. You'd need different hardware/drivers for Mac/Linux.

## Summary

1. ✅ Configure local service to accept network connections (`0.0.0.0:8765`)
2. ✅ Find local computer's IP address
3. ✅ Configure firewall to allow port 8765
4. ✅ Start fingerprint service locally
5. ✅ Configure live server with local IP in `.env`
6. ✅ Test browser connection
7. ✅ Set static IP address
8. ✅ Configure auto-start on boot

## Support

If you continue to have issues:

1. Check console logs in:
   - Browser (F12 → Console)
   - Fingerprint service terminal
   - Laravel logs (`storage/logs/laravel.log`)

2. Verify network connectivity:
   - `ping 192.168.1.100` (your local IP)
   - `telnet 192.168.1.100 8765` (test port connection)

3. Check Windows Event Viewer for service errors

4. Review firewall logs

## Additional Resources

- Fingerprint Service README: `kiosk-service/README.md`
- Remote Deployment Guide: `kiosk-service/docs/REMOTE-DEPLOYMENT.md`
- Driver Installation: `kiosk-service/docs/BUILD_ADDON.md`
