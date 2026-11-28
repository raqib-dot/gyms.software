package com.gymsoftware.kioskwebview;

import android.util.Log;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import java.net.Inet4Address;
import java.net.InetAddress;
import java.net.NetworkInterface;
import java.util.Collections;
import java.util.regex.Pattern;

/**
 * A second address for the tablet, on a network it is not otherwise on.
 *
 * A printer fresh from the box sits on a fixed address of its maker's
 * choosing, 192.168.123.100 say, which is not the gym's network, so nothing
 * on the gym's network can talk to it. With root the tablet can borrow an
 * address on the printer's network for as long as it takes to find the
 * printer and move it over. The alias is removed again whatever happens.
 *
 * Sockets that use the alias must bind to it: left to itself the tablet
 * sends from its usual address, which the printer has no way to answer.
 */
final class NetworkAlias {

    private static final String TAG = "GymNetworkAlias";

    /** The last number of the borrowed address: high, where a printer's fixed address never is. */
    static final int LAST_OCTET = 250;

    private static final Pattern SUBNET = Pattern.compile("^\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}$");

    private static final long COMMAND_TIMEOUT_MS = 5_000L;

    @NonNull
    final String subnet;
    @NonNull
    final String networkInterface;
    @NonNull
    final InetAddress address;

    private NetworkAlias(@NonNull String subnet, @NonNull String networkInterface, @NonNull InetAddress address) {
        this.subnet = subnet;
        this.networkInterface = networkInterface;
        this.address = address;
    }

    /**
     * Borrow an address on this network ("192.168.123"), on the adapter that
     * carries the gym's network. Null when the tablet has no root, the subnet
     * is not one, or the adapter cannot be found; nothing is left behind then.
     */
    @Nullable
    static NetworkAlias borrow(@NonNull String subnet, @NonNull String localSubnet) {
        if (!SUBNET.matcher(subnet).matches()) {
            return null;
        }

        String adapter = interfaceCarrying(localSubnet);
        if (adapter == null || !RootShell.available()) {
            return null;
        }

        String ip = subnet + "." + LAST_OCTET;
        InetAddress address;
        try {
            address = InetAddress.getByName(ip);
        } catch (Exception e) {
            return null;
        }

        // A previous borrow that never got released, after a crash say, is
        // cleared first so the add does not fail on "already exists".
        RootShell.run("ip addr del " + ip + "/24 dev " + adapter + " 2>/dev/null; ip addr add " + ip + "/24 dev " + adapter, COMMAND_TIMEOUT_MS);
        if (!holds(ip)) {
            Log.w(TAG, "Could not borrow " + ip + " on " + adapter);

            return null;
        }

        return new NetworkAlias(subnet, adapter, address);
    }

    /** Give the address back. Safe to call more than once. */
    void release() {
        RootShell.run("ip addr del " + address.getHostAddress() + "/24 dev " + networkInterface, COMMAND_TIMEOUT_MS);
    }

    /** The name of the adapter ("eth0", "wlan0") with an address on this network. */
    @Nullable
    static String interfaceCarrying(@NonNull String subnet) {
        try {
            for (NetworkInterface network : Collections.list(NetworkInterface.getNetworkInterfaces())) {
                for (InetAddress address : Collections.list(network.getInetAddresses())) {
                    if (address instanceof Inet4Address && subnetOf(address.getHostAddress()).equals(subnet)) {
                        return network.getName();
                    }
                }
            }
        } catch (Exception e) {
            // No adapters to speak of.
        }

        return null;
    }

    /** "192.168.1" out of "192.168.1.50"; the whole text when it has no dot. */
    @NonNull
    static String subnetOf(@Nullable String ip) {
        String text = ip == null ? "" : ip;
        int lastDot = text.lastIndexOf('.');

        return lastDot > 0 ? text.substring(0, lastDot) : text;
    }

    private static boolean holds(@NonNull String ip) {
        try {
            for (NetworkInterface network : Collections.list(NetworkInterface.getNetworkInterfaces())) {
                for (InetAddress address : Collections.list(network.getInetAddresses())) {
                    if (ip.equals(address.getHostAddress())) {
                        return true;
                    }
                }
            }
        } catch (Exception e) {
            // Treated as not held.
        }

        return false;
    }
}
