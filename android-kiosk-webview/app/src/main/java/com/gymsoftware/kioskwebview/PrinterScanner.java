package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import java.net.Inet4Address;
import android.util.Log;

import java.net.InetAddress;
import java.net.InetSocketAddress;
import java.net.NetworkInterface;
import java.net.Socket;
import java.util.ArrayList;
import java.util.Collections;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.TreeMap;
import java.util.concurrent.Callable;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;

/**
 * Looks for receipt printers on the network the tablet is on.
 *
 * A receipt printer listens on port 9100 (a few Star models on 9101), so every
 * address on the tablet's own network is tried on those two ports. Whatever
 * answers is offered to the cashier as a printer.
 *
 * Nothing is ever sent to a printer here. A print port prints whatever it is
 * given, so asking it what it is would feed paper out of every printer in the
 * building. The connection is opened and dropped, and that is all.
 *
 * Even that is enough to make some cheap printers feed a blank slip, because
 * they take any connection for a job. Two things keep it rare: printers the
 * gym has already set up are not tried at all, and the connection is dropped
 * with a reset, which a printer reads as a job that was called off.
 *
 * A printer fresh from the box is usually on a fixed address of its maker's
 * choosing, 192.168.123.100 say, so it is on no network the tablet is on
 * and the search above cannot see it. On a rooted tablet the search goes on
 * to borrow an address on each of those factory networks and look there too
 * ({@link #scanFactoryNetworks}). What it finds there cannot be printed to
 * until it is moved onto the gym's network, which the Device hub offers.
 */
final class PrinterScanner {

    private static final String TAG = "GymPrinterScan";

    /** 9100 is what nearly every receipt printer uses. 9101 is here for some Star models. */
    static final int[] PRINT_PORTS = {9100, 9101};

    /**
     * The networks printers come out of the box on. 192.168.123.x is the
     * Ethernet module in most cheap 80mm printers (Xprinter, GPrinter and
     * their relatives); 192.168.192.x is Epson's; 192.168.0.x is where a
     * number of others and most home routers sit.
     */
    static final String[] FACTORY_SUBNETS = {"192.168.123", "192.168.192", "192.168.0"};

    // An address with nothing on it costs the whole wait, so this is short,
    // but long enough for a printer on slow Wi-Fi to answer.
    private static final int CONNECT_TIMEOUT_MS = 600;

    // A cheap access point drops connections when it is asked for too many at
    // once, and a dropped connection is a printer that was not found.
    private static final int MAX_AT_ONCE = 48;

    /** A tablet with a few virtual networks must not be made to search them all. */
    private static final int MAX_SUBNETS = 2;

    // Phone networks, VPNs and the like. No printer is on any of them.
    private static final String[] SKIPPED_INTERFACES = {"tun", "ppp", "rmnet", "ccmni", "pdp", "dummy", "p2p", "docker", "veth"};

    /** Something that answered on a print port. */
    static final class Found {
        @NonNull
        final String host;
        final int port;
        /**
         * The factory network it was found on ("192.168.123"), or null for a
         * printer on the gym's own network. One on a factory network cannot
         * be printed to from here until it has been moved.
         */
        @Nullable
        final String network;

        Found(@NonNull String host, int port) {
            this(host, port, null);
        }

        Found(@NonNull String host, int port, @Nullable String network) {
            this.host = host;
            this.port = port;
            this.network = network;
        }

        boolean onFactoryNetwork() {
            return network != null;
        }

        /** The address as it is typed into the Device hub: the port is left off when it is the usual one. */
        @NonNull
        String address() {
            return port == PrinterTarget.DEFAULT_PORT ? host : host + ":" + port;
        }
    }

    /**
     * The networks this tablet is on, as the first three numbers of their
     * addresses ("192.168.1"). Wi-Fi and a wired adapter both count.
     *
     * Empty when the tablet is on no local network at all.
     */
    @NonNull
    static List<String> localSubnets() {
        List<InetAddress> addresses = new ArrayList<>();
        try {
            for (NetworkInterface network : Collections.list(NetworkInterface.getNetworkInterfaces())) {
                if (!network.isUp() || network.isLoopback() || isSkipped(network.getName())) {
                    continue;
                }

                addresses.addAll(Collections.list(network.getInetAddresses()));
            }
        } catch (Exception e) {
            // No list of networks, so no networks.
        }

        return subnetsOf(addresses);
    }

    /** The local networks among these addresses, in the order given, each once. */
    @NonNull
    static List<String> subnetsOf(@NonNull List<InetAddress> addresses) {
        Set<String> subnets = new LinkedHashSet<>();
        for (InetAddress address : addresses) {
            // Only a private address is a network a gym's own printer is on.
            if (!(address instanceof Inet4Address) || !address.isSiteLocalAddress()) {
                continue;
            }

            String text = address.getHostAddress();
            int lastDot = text == null ? -1 : text.lastIndexOf('.');
            if (lastDot > 0) {
                subnets.add(text.substring(0, lastDot));
            }
            if (subnets.size() >= MAX_SUBNETS) {
                break;
            }
        }

        return new ArrayList<>(subnets);
    }

    private static boolean isSkipped(@Nullable String interfaceName) {
        String name = interfaceName == null ? "" : interfaceName.toLowerCase(Locale.US);
        for (String prefix : SKIPPED_INTERFACES) {
            if (name.startsWith(prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The host out of an address as a gym typed it: "tcp://192.168.1.50:9100"
     * and "192.168.1.50" both give "192.168.1.50". Null for a Bluetooth
     * printer, which is not on the network.
     */
    @Nullable
    static String hostOf(@Nullable String address) {
        PrinterTarget target = PrinterTarget.parse("", address);

        return target == null ? null : target.host;
    }

    /** Try every address on these networks. Blocks until all of them have answered or been given up on. */
    @NonNull
    List<Found> scan(@NonNull List<String> subnets, @NonNull Set<String> skipHosts) {
        return scan(subnets, skipHosts, PRINT_PORTS, CONNECT_TIMEOUT_MS);
    }

    /**
     * @param subnets   the first three numbers of each network, as localSubnets() gives them
     * @param skipHosts addresses not to try: the printers already set up
     * @param ports     the ports a printer might be listening on, most likely first
     */
    @NonNull
    List<Found> scan(@NonNull List<String> subnets, @NonNull Set<String> skipHosts, @NonNull int[] ports, int timeoutMs) {
        return scan(subnets, skipHosts, ports, timeoutMs, null);
    }

    /**
     * The factory networks worth a look: the ones the tablet is not on
     * already, since those were searched the ordinary way.
     */
    @NonNull
    static List<String> factorySubnetsToSearch(@NonNull List<String> localSubnets) {
        List<String> subnets = new ArrayList<>();
        for (String factory : FACTORY_SUBNETS) {
            if (!localSubnets.contains(factory)) {
                subnets.add(factory);
            }
        }

        return subnets;
    }

    /**
     * Look on the networks printers ship on, by borrowing an address on each
     * in turn. Needs root; a tablet without it finds nothing here, quietly.
     * Each printer found carries the network it is on.
     */
    @NonNull
    List<Found> scanFactoryNetworks(@NonNull List<String> localSubnets, @NonNull Set<String> skipHosts) {
        List<Found> found = new ArrayList<>();
        if (localSubnets.isEmpty()) {
            return found;
        }

        for (String subnet : factorySubnetsToSearch(localSubnets)) {
            NetworkAlias alias = NetworkAlias.borrow(subnet, localSubnets.get(0));
            if (alias == null) {
                // No root, most likely. The rest would fail the same way.
                return found;
            }

            try {
                for (Found printer : scan(Collections.singletonList(subnet), skipHosts, PRINT_PORTS, CONNECT_TIMEOUT_MS, alias.address)) {
                    found.add(new Found(printer.host, printer.port, subnet));
                }
            } finally {
                alias.release();
            }
        }

        if (!found.isEmpty()) {
            Log.i(TAG, "Found " + found.size() + " printer(s) still on a factory network");
        }

        return found;
    }

    /**
     * @param from the address to send from, for a network the tablet has
     *             only borrowed an address on; null to send from its usual one
     */
    @NonNull
    List<Found> scan(@NonNull List<String> subnets, @NonNull Set<String> skipHosts, @NonNull int[] ports, int timeoutMs,
                     @Nullable InetAddress from) {
        List<String> hosts = new ArrayList<>();
        for (String subnet : subnets) {
            for (int last = 1; last <= 254; last++) {
                String host = subnet + "." + last;
                if (!skipHosts.contains(host)) {
                    hosts.add(host);
                }
            }
        }

        ExecutorService pool = Executors.newFixedThreadPool(MAX_AT_ONCE);
        try {
            List<Callable<Found>> probes = new ArrayList<>();
            for (final String host : hosts) {
                for (final int port : ports) {
                    probes.add(() -> answers(host, port, timeoutMs, from) ? new Found(host, port) : null);
                }
            }

            // Kept in address order, and one row per printer: a printer open
            // on both ports is offered on the first, which is the usual one.
            Map<String, Found> found = new TreeMap<>(PrinterScanner::compareHosts);
            for (Future<Found> probe : pool.invokeAll(probes)) {
                Found answer;
                try {
                    answer = probe.get();
                } catch (Exception e) {
                    continue;
                }

                if (answer != null && !found.containsKey(answer.host)) {
                    found.put(answer.host, answer);
                }
            }

            return new ArrayList<>(found.values());
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();

            return new ArrayList<>();
        } finally {
            pool.shutdownNow();
        }
    }

    /** Whether something is listening at this address. Nothing is sent. */
    static boolean answers(@NonNull String host, int port, int timeoutMs) {
        return answers(host, port, timeoutMs, null);
    }

    private static boolean answers(@NonNull String host, int port, int timeoutMs, @Nullable InetAddress from) {
        try (Socket socket = new Socket()) {
            if (from != null) {
                socket.bind(new InetSocketAddress(from, 0));
            }
            socket.connect(new InetSocketAddress(host, port), timeoutMs);
            // Dropped with a reset and not a goodbye, so a printer that takes
            // any connection for a job sees one that was called off.
            try {
                socket.setSoLinger(true, 0);
            } catch (Exception e) {
                // It is closed either way.
            }

            return true;
        } catch (Exception e) {
            return false;
        }
    }

    /** 192.168.1.9 before 192.168.1.10, which sorting as text gets wrong. */
    private static int compareHosts(@NonNull String a, @NonNull String b) {
        String[] left = a.split("\\.");
        String[] right = b.split("\\.");
        for (int i = 0; i < Math.min(left.length, right.length); i++) {
            int difference;
            try {
                difference = Integer.compare(Integer.parseInt(left[i]), Integer.parseInt(right[i]));
            } catch (NumberFormatException e) {
                difference = left[i].compareTo(right[i]);
            }
            if (difference != 0) {
                return difference;
            }
        }

        return Integer.compare(left.length, right.length);
    }
}
