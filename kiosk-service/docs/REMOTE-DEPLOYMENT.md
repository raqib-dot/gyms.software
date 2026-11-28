# Remote Deployment Guide - Fingerprint Scanner

## Overview

This guide explains how to use a USB fingerprint scanner connected to your **local computer** while your gym software runs on a **remote/live server**.

## Architecture

```
┌──────────────────────┐         ┌─────────────────────┐
│  Local Computer      │         │   Live Server       │
│  with USB Device     │         │   (Remote)          │
├──────────────────────┤         ├─────────────────────┤
│                      │         │                     │
│  URU 4500 Scanner    │         │  Laravel App        │
│         ↕            │         │  (Database)         │
│  Kiosk Service       │         │  (Biometric API)    │
│  (WebSocket: 8765)   │         │                     │
│         ↕            │         │                     │
└──────────────────────┘         └─────────────────────┘
          ↕                                ↕
          └──────────── Browser ───────────┘
                    (Fingerprint Bridge)
```

The browser acts as a bridge:
- Connects to **local WebSocket** for fingerprint capture
- Sends captured data to **remote server** for verification/enrollment

## Setup Instructions

### Step 1: Configure Local Fingerprint Service

1. On your **local computer** (where USB scanner is connected), navigate to the kiosk-service directory:
   ```bash
   cd kiosk-service
   ```

2. Copy the configuration example:
   ```bash
   copy .env.example .env
   ```

3. Edit `.env` and set:
   ```env
   FINGERPRINT_SERVICE_HOST=0.0.0.0
   FINGERPRINT_SERVICE_PORT=8765
   FINGERPRINT_SERVICE_SIMULATION=false
   ```

   **Important:** Setting `HOST=0.0.0.0` allows the service to accept connections from network devices (not just localhost).

### Step 2: Start Local Fingerprint Service

On your **local computer**:

```bash
cd kiosk-service
npm start
```

You should see:
```
Fingerprint service started on ws://0.0.0.0:8765
```

**Important:** Make sure your firewall allows incoming connections on port 8765.

### Step 3: Find Your Local Computer's IP Address

You need to know the IP address of the computer running the fingerprint service:

**Windows:**
```powershell
ipconfig
```
Look for "IPv4 Address" (e.g., `192.168.1.100`)

**Important:** Use your local network IP (192.168.x.x), not 127.0.0.1 or localhost.

### Step 4: Configure Remote Server

On your **live/remote server**, update the Laravel `.env` file:

```env
# Local Fingerprint Service Configuration
# This should be the LOCAL IP address of the computer with the USB scanner
KIOSK_LOCAL_FINGERPRINT_WS_URL=ws://192.168.1.100:8765

# Remote Biometric Configuration
# Keep the BiometricService configured to use local matching
BIOMETRIC_URL=
BIOMETRIC_API_KEY=
```

### Step 5: Update Kiosk Configuration

The kiosk views will automatically use the fingerprint bridge when `KIOSK_LOCAL_FINGERPRINT_WS_URL` is set in your config.

## Testing the Connection

### Test 1: Check Local Service from Browser

Open a browser on ANY computer on your network and open the browser console (F12), then run:

```javascript
const ws = new WebSocket('ws://192.168.1.100:8765');
ws.onopen = () => console.log('Connected!');
ws.onmessage = (e) => console.log('Message:', e.data);
ws.onerror = (e) => console.error('Error:', e);
```

Replace `192.168.1.100` with your actual local computer's IP.

### Test 2: Check from Remote Server

Access your kiosk page from the remote server:
```
https://your-gym-software.com/kiosk/1
```

Open browser console (F12) and check for:
- "✓ Connected to local fingerprint service"
- "Scanner ready: true"

## Troubleshooting

### Error: "Failed to connect to local fingerprint service"

**Possible causes:**

1. **Firewall blocking connections**
   - Windows: Allow port 8765 in Windows Firewall
   - Add firewall rule: `Settings → Windows Security → Firewall → Advanced → Inbound Rules → New Rule`

2. **Wrong IP address**
   - Make sure you're using the local network IP (192.168.x.x)
   - Don't use 127.0.0.1 or localhost when accessing from remote

3. **Service not running**
   - Check fingerprint service is running: look for console output
   - Verify: `netstat -ano | findstr :8765`

4. **Network configuration**
   - Ensure both computers are on same network
   - Check router/network allows inter-device communication

### Error: "WebSocket connection refused"

**Solutions:**

1. Verify service is bound to `0.0.0.0` not `127.0.0.1`:
   ```bash
   # Check in kiosk-service/.env
   FINGERPRINT_SERVICE_HOST=0.0.0.0
   ```

2. Restart the service after changing config:
   ```bash
   # Stop service (Ctrl+C)
   # Start again
   npm start
   ```

### Using HTTPS Remote Server with WS (not WSS)

If your remote server uses HTTPS, browsers will block `ws://` connections due to mixed content.

**Solution Options:**

1. **SSL/TLS for Local Service (Recommended for Production)**
   - Set up local SSL certificate
   - Use `wss://` instead of `ws://`
   - See advanced SSL configuration section

2. **Allow Insecure Content (Development Only)**
   - Chrome: Click shield icon in address bar → "Load unsafe scripts"
   - Firefox: Click shield icon → "Disable protection"
   - **Not recommended for production**

3. **Use HTTP for Kiosk Pages (if possible)**
   - If kiosk is on local network, serve kiosk pages via HTTP
   - Keep admin/member pages on HTTPS

## Auto-Start on Boot (Recommended)

For production kiosks, you want the fingerprint service to start automatically.

### Windows Task Scheduler

1. Open Task Scheduler
2. Create Task:
   - Name: "Fingerprint Service"
   - Trigger: At startup (with 30 second delay)
   - Action: Start program
     - Program: `cmd.exe`
     - Arguments: `/c "C:\path\to\kiosk-service\scripts\start-kiosk-service.bat"`
   - Settings:
     - Run whether user logged on or not
     - Run with highest privileges
     - If fails, restart every 1 minute

## Network Security

### Recommended Setup

1. **Isolate kiosk network:** Keep fingerprint kiosks on isolated VLAN
2. **Firewall rules:** Only allow WebSocket port (8765) from kiosk IPs
3. **No internet access:** Fingerprint service doesn't need internet
4. **VPN option:** Use VPN if kiosk is at remote location

### Advanced: Add WebSocket Authentication

If you need extra security, you can add token-based authentication to the WebSocket connection.

Modify `kiosk-service/src/fingerprint/websocket.mjs` to require auth tokens (consult with your security team).

## Multi-Kiosk Setup

If you have multiple kiosks:

1. **Option A: One service per kiosk**
   - Each kiosk computer runs its own fingerprint service
   - Configure each with unique local IP
   ```env
   # Kiosk 1: ws://192.168.1.100:8765
   # Kiosk 2: ws://192.168.1.101:8765
   # Kiosk 3: ws://192.168.1.102:8765
   ```

2. **Option B: Centralized service (not recommended)**
   - One computer with multiple USB hubs
   - More complex, harder to maintain
   - Only if kiosks are physically close

## Summary

1. ✅ Install the kiosk service on the **local computer** with the USB scanner
2. ✅ Configure to bind to `0.0.0.0:8765`
3. ✅ Allow firewall access to port 8765
4. ✅ Get local computer's IP address (192.168.x.x)
5. ✅ Configure remote server with `KIOSK_LOCAL_FINGERPRINT_WS_URL=ws://192.168.x.x:8765`
6. ✅ Test connection from browser
7. ✅ Set up auto-start on boot

## Support

If you encounter issues:

1. Check console logs in both browser (F12) and fingerprint service terminal
2. Verify network connectivity with `ping`
3. Check firewall rules
4. Test WebSocket directly (see Test 1 above)
5. Review error messages carefully

## Advanced Configuration

### Static IP Address

For production, assign a **static IP** to your fingerprint service computer:

1. Open Network Settings
2. Change IPv4 from DHCP to Manual
3. Set static IP (e.g., 192.168.1.100)
4. Set subnet mask (usually 255.255.255.0)
5. Set gateway (your router IP)
6. Set DNS (8.8.8.8 or your router)

This prevents the IP from changing and breaking your configuration.

### Using Different Port

If port 8765 is already used:

```env
# Local service
FINGERPRINT_SERVICE_PORT=9999

# Remote server config
KIOSK_LOCAL_FINGERPRINT_WS_URL=ws://192.168.1.100:9999
```

Remember to update firewall rules for the new port.
