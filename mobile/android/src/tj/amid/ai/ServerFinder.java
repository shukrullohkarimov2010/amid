package tj.amid.ai;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStreamReader;
import java.net.HttpURLConnection;
import java.net.Inet4Address;
import java.net.InetAddress;
import java.net.InetSocketAddress;
import java.net.NetworkInterface;
import java.net.Proxy;
import java.net.Socket;
import java.net.URI;
import java.net.URL;
import java.util.ArrayList;
import java.util.Collections;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Set;
import java.util.concurrent.Callable;
import java.util.concurrent.CompletionService;
import java.util.concurrent.ExecutionException;
import java.util.concurrent.ExecutorCompletionService;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.regex.Pattern;

/**
 * Ищет сервер Амид AI в той же сети Wi-Fi: адрес ноутбука меняется вместе с сетью, поэтому приложение обходит
 * соседние адреса и спрашивает у каждого метку сервера. Все методы, кроме {@link #isLocal}, ходят в сеть
 * и вызываются не из главного потока.
 */
final class ServerFinder {
    static final int PORT = 8198;
    private static final String PATH = "/amid-ai-server";
    private static final String MARK = "amid-ai";
    private static final int CONNECT_TIMEOUT = 900;
    private static final int READ_TIMEOUT = 2000;
    private static final int THREADS = 64;
    private static final Pattern PRIVATE_HOST =
            Pattern.compile("(10\\.\\d+|192\\.168|172\\.(1[6-9]|2\\d|3[01]))\\.\\d+\\.\\d+");

    private ServerFinder() {
    }

    /** Адрес компьютера в домашней или офисной сети. Интернет-адрес искать заново нельзя. */
    static boolean isLocal(String address) {
        URI uri = parsed(address);

        return uri != null && uri.getHost() != null && PRIVATE_HOST.matcher(uri.getHost()).matches();
    }

    private static URI parsed(String address) {
        try {
            return address == null ? null : URI.create(address);
        } catch (IllegalArgumentException e) {
            return null;
        }
    }

    /** По этому адресу отвечает сервер Амид AI. */
    static boolean answers(String address, int connectTimeout) {
        HttpURLConnection connection = null;

        try {
            connection = (HttpURLConnection) new URL(address + PATH).openConnection(Proxy.NO_PROXY);
            connection.setConnectTimeout(connectTimeout);
            connection.setReadTimeout(READ_TIMEOUT);
            connection.setInstanceFollowRedirects(false);

            if (connection.getResponseCode() != 200) {
                return false;
            }

            try (BufferedReader reader = new BufferedReader(new InputStreamReader(connection.getInputStream(), "UTF-8"))) {
                return MARK.equals(reader.readLine());
            }
        } catch (IOException | RuntimeException e) {
            return false;
        } finally {
            if (connection != null) {
                connection.disconnect();
            }
        }
    }

    /** Порт открыт: для сервера без метки, адрес которого ввели вручную. */
    static boolean reachable(String address) {
        URI uri = parsed(address);

        if (uri == null || uri.getHost() == null) {
            return false;
        }

        int port = uri.getPort() != -1 ? uri.getPort() : ("https".equals(uri.getScheme()) ? 443 : 80);

        try (Socket socket = new Socket(Proxy.NO_PROXY)) {
            socket.connect(new InetSocketAddress(uri.getHost(), port), READ_TIMEOUT);

            return true;
        } catch (IOException | RuntimeException e) {
            return false;
        }
    }

    /** Свои адреса телефона в локальных сетях, без мобильного интернета. */
    static List<String> ownAddresses() {
        List<String> own = new ArrayList<>();

        try {
            for (NetworkInterface network : Collections.list(NetworkInterface.getNetworkInterfaces())) {
                String name = network.getName();

                if (!network.isUp() || network.isLoopback() || name.startsWith("rmnet") || name.startsWith("ccmni")) {
                    continue;
                }

                for (InetAddress address : Collections.list(network.getInetAddresses())) {
                    if (address instanceof Inet4Address && address.isSiteLocalAddress()) {
                        // Wi-Fi проверяется первым.
                        own.add(name.startsWith("wlan") ? 0 : own.size(), address.getHostAddress());
                    }
                }
            }
        } catch (IOException e) {
            // Сетей нет — искать негде.
        }

        return own;
    }

    /** Первый сервер среди соседей своих адресов (x.y.z.1–254) или null. */
    static String find(List<String> own, final int port) {
        Set<String> hosts = new LinkedHashSet<>();

        for (String address : own) {
            String prefix = address.substring(0, address.lastIndexOf('.') + 1);

            for (int last = 1; last <= 254; last++) {
                hosts.add(prefix + last);
            }
        }

        ExecutorService pool = Executors.newFixedThreadPool(THREADS);
        CompletionService<String> results = new ExecutorCompletionService<>(pool);

        try {
            for (final String host : hosts) {
                results.submit(new Callable<String>() {
                    @Override
                    public String call() {
                        String address = "http://" + host + ":" + port;

                        return answers(address, CONNECT_TIMEOUT) ? address : null;
                    }
                });
            }

            for (int done = 0; done < hosts.size(); done++) {
                String found = results.take().get();

                if (found != null) {
                    return found;
                }
            }
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        } catch (ExecutionException e) {
            return null;
        } finally {
            pool.shutdownNow();
        }

        return null;
    }
}
