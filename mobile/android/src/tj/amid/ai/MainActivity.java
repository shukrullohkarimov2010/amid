package tj.amid.ai;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.ContentValues;
import android.content.Context;
import android.content.DialogInterface;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Insets;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.provider.MediaStore;
import android.text.InputType;
import android.util.Base64;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.webkit.CookieManager;
import android.webkit.DownloadListener;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import java.io.File;
import java.io.FileOutputStream;
import java.io.OutputStream;

/**
 * Окно с веб-приложением Амид AI: вход, чат и отчёты работают на сервере, телефон их только показывает.
 */
public class MainActivity extends Activity {
    private static final String PREFERENCES = "amid";
    private static final String SERVER = "server";
    private static final String CHANGE_SERVER = "tj.amid.ai.CHANGE_SERVER";
    private static final int PICK_FILE = 1;

    /*
     * Страница сохраняет картинку графика ссылкой на blob и сразу отзывает её, поэтому DownloadListener
     * не успевает. Сам объект запоминается при создании ссылки и передаётся приложению.
     */
    private static final String BLOB_DOWNLOADS = "(function(){if(window.__amid)return;window.__amid=1;"
            + "var blobs={},create=URL.createObjectURL,click=HTMLAnchorElement.prototype.click;"
            + "URL.createObjectURL=function(b){var u=create.call(URL,b);blobs[u]=b;return u;};"
            + "HTMLAnchorElement.prototype.click=function(){var b=blobs[this.href],n=this.download;"
            + "if(!b||!n){return click.call(this);}var r=new FileReader();"
            + "r.onload=function(){AmidApp.save(n,b.type,r.result.split(',')[1]);};r.readAsDataURL(b);};})();";

    private WebView web;
    private ProgressBar progress;
    private LinearLayout errorPanel;
    private TextView errorText;
    private ProgressBar searchSpinner;
    private Button retryButton;
    private ValueCallback<Uri[]> fileChoice;
    private boolean failed;
    private boolean searching;
    private boolean searchedAfterError;

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        buildLayout();
        configureWeb();

        if (CHANGE_SERVER.equals(getIntent().getAction())) {
            askServer();
        }

        if (server() == null || state == null || web.restoreState(state) == null) {
            connect(false);
        }
    }

    /** Телефон могли перевести в другую сеть, пока приложение было свёрнуто. */
    @Override
    protected void onResume() {
        super.onResume();
        final String saved = server();

        if (searching || web.getUrl() == null || !ServerFinder.isLocal(saved)) {
            return;
        }

        new Thread(new Runnable() {
            @Override
            public void run() {
                if (ServerFinder.answers(saved, 2000) || ServerFinder.reachable(saved)) {
                    return;
                }

                runOnUiThread(new Runnable() {
                    @Override
                    public void run() {
                        connect(false);
                    }
                });
            }
        }).start();
    }

    /**
     * Открывает сервер. Адрес в локальной сети сначала проверяется, и если он не отвечает (ноутбук получил другой
     * адрес), сервер ищется в той же сети. Интернет-адрес открывается как есть.
     *
     * @param anew искать заново, не глядя на сохранённый адрес
     */
    private void connect(final boolean anew) {
        final String saved = server();

        if (!anew && saved != null && !ServerFinder.isLocal(saved)) {
            open(saved);

            return;
        }

        if (searching) {
            return;
        }

        searching = true;
        showSearching();

        new Thread(new Runnable() {
            @Override
            public void run() {
                String found = !anew && saved != null && ServerFinder.answers(saved, 1500) ? saved : null;

                if (found == null) {
                    found = ServerFinder.find(ServerFinder.ownAddresses(), ServerFinder.PORT);
                }

                if (found == null && saved != null && ServerFinder.reachable(saved)) {
                    found = saved;
                }

                final String address = found;
                runOnUiThread(new Runnable() {
                    @Override
                    public void run() {
                        connected(saved, address);
                    }
                });
            }
        }).start();
    }

    private void connected(String saved, String found) {
        searching = false;

        // Пока шёл поиск, приложение могли закрыть или ввести адрес вручную.
        if (isDestroyed() || (saved == null ? server() != null : !saved.equals(server()))) {
            return;
        }

        if (found == null) {
            failed = true;
            showError(getString(R.string.not_found));

            return;
        }

        // Тот же сервер, и страница на месте: не перезагружать, чтобы не потерять набранное.
        if (found.equals(saved) && web.getUrl() != null && !failed) {
            errorPanel.setVisibility(View.GONE);

            return;
        }

        if (!found.equals(saved)) {
            preferences().edit().putString(SERVER, found).apply();
            web.clearHistory();
        }

        open(found);
    }

    private void showSearching() {
        errorText.setText(R.string.searching);
        searchSpinner.setVisibility(View.VISIBLE);
        retryButton.setVisibility(View.GONE);
        errorPanel.setVisibility(View.VISIBLE);
    }

    private void showError(String message) {
        errorText.setText(message);
        searchSpinner.setVisibility(View.GONE);
        retryButton.setVisibility(View.VISIBLE);
        errorPanel.setVisibility(View.VISIBLE);
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);

        if (CHANGE_SERVER.equals(intent.getAction())) {
            askServer();
        }
    }

    @Override
    protected void onSaveInstanceState(Bundle state) {
        super.onSaveInstanceState(state);
        web.saveState(state);
    }

    @Override
    protected void onPause() {
        CookieManager.getInstance().flush();
        super.onPause();
    }

    @Override
    @SuppressWarnings("deprecation")
    public void onBackPressed() {
        if (errorPanel.getVisibility() != View.VISIBLE && web.canGoBack()) {
            web.goBack();
        } else {
            super.onBackPressed();
        }
    }

    @Override
    protected void onActivityResult(int request, int result, Intent data) {
        if (request == PICK_FILE && fileChoice != null) {
            fileChoice.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(result, data));
            fileChoice = null;
        }
    }

    private void buildLayout() {
        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(getColor(R.color.surface));

        web = new WebView(this);
        root.addView(web, match());

        progress = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progress.setMax(100);
        root.addView(progress, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(3), Gravity.TOP));

        errorPanel = new LinearLayout(this);
        errorPanel.setOrientation(LinearLayout.VERTICAL);
        errorPanel.setGravity(Gravity.CENTER);
        errorPanel.setPadding(dp(24), dp(24), dp(24), dp(24));
        errorPanel.setBackgroundColor(getColor(R.color.surface));
        errorPanel.setVisibility(View.GONE);

        searchSpinner = new ProgressBar(this);
        searchSpinner.setVisibility(View.GONE);
        errorPanel.addView(searchSpinner, new LinearLayout.LayoutParams(dp(48), dp(48)));

        errorText = new TextView(this);
        errorText.setTextColor(getColor(R.color.text));
        errorText.setTextSize(16);
        errorText.setGravity(Gravity.CENTER);
        errorText.setPadding(0, dp(8), 0, dp(16));
        errorPanel.addView(errorText);
        retryButton = button(R.string.retry, new View.OnClickListener() {
            @Override
            public void onClick(View view) {
                String saved = server();

                if (saved == null || ServerFinder.isLocal(saved)) {
                    connect(false);
                } else {
                    open(web.getUrl() == null ? saved : web.getUrl());
                }
            }
        });
        errorPanel.addView(retryButton);
        errorPanel.addView(button(R.string.change_server, new View.OnClickListener() {
            @Override
            public void onClick(View view) {
                askServer();
            }
        }));
        root.addView(errorPanel, match());

        // Android 15 рисует окно под системными панелями и клавиатурой: отступы задаются здесь.
        root.setOnApplyWindowInsetsListener(new View.OnApplyWindowInsetsListener() {
            @Override
            @SuppressWarnings("deprecation")
            public WindowInsets onApplyWindowInsets(View view, WindowInsets insets) {
                if (Build.VERSION.SDK_INT >= 30) {
                    Insets bars = insets.getInsets(WindowInsets.Type.systemBars()
                            | WindowInsets.Type.ime() | WindowInsets.Type.displayCutout());
                    view.setPadding(bars.left, bars.top, bars.right, bars.bottom);

                    return WindowInsets.CONSUMED;
                }

                view.setPadding(insets.getSystemWindowInsetLeft(), insets.getSystemWindowInsetTop(),
                        insets.getSystemWindowInsetRight(), insets.getSystemWindowInsetBottom());

                return insets.consumeSystemWindowInsets();
            }
        });

        setContentView(root);
    }

    private void configureWeb() {
        WebSettings settings = web.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(false);
        settings.setBuiltInZoomControls(true);
        settings.setDisplayZoomControls(false);

        CookieManager.getInstance().setAcceptCookie(true);
        web.addJavascriptInterface(new Saver(), "AmidApp");

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                if (ownPage(request.getUrl().toString())) {
                    return false;
                }

                try {
                    startActivity(new Intent(Intent.ACTION_VIEW, request.getUrl()));
                } catch (ActivityNotFoundException ignored) {
                    // Открыть такую ссылку на телефоне нечем.
                }

                return true;
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (!request.isForMainFrame()) {
                    return;
                }

                failed = true;

                // Адрес в локальной сети перестал отвечать: один раз поискать сервер заново.
                if (ServerFinder.isLocal(server()) && !searchedAfterError) {
                    searchedAfterError = true;
                    connect(false);
                } else if (!searching) {
                    showError(getString(R.string.unreachable, server()));
                }
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                if (!failed && !searching) {
                    errorPanel.setVisibility(View.GONE);
                    searchedAfterError = false;
                }

                if (ownPage(url)) {
                    view.evaluateJavascript(BLOB_DOWNLOADS, null);
                }

                CookieManager.getInstance().flush();
            }
        });

        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int value) {
                progress.setProgress(value);
                progress.setVisibility(value < 100 ? View.VISIBLE : View.GONE);
            }

            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (fileChoice != null) {
                    fileChoice.onReceiveValue(null);
                }

                fileChoice = callback;

                try {
                    startActivityForResult(params.createIntent(), PICK_FILE);
                } catch (ActivityNotFoundException e) {
                    fileChoice = null;

                    return false;
                }

                return true;
            }
        });

        web.setDownloadListener(new DownloadListener() {
            @Override
            public void onDownloadStart(String url, String userAgent, String disposition, String type, long length) {
                if (!url.startsWith("http")) {
                    return;
                }

                String name = URLUtil.guessFileName(url, disposition, type);
                DownloadManager.Request request = new DownloadManager.Request(Uri.parse(url));
                String cookie = CookieManager.getInstance().getCookie(url);

                if (cookie != null && ownPage(url)) {
                    request.addRequestHeader("Cookie", cookie);
                }

                request.addRequestHeader("User-Agent", userAgent);
                request.setMimeType(type);
                request.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);

                if (Build.VERSION.SDK_INT >= 29) {
                    request.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
                } else {
                    request.setDestinationInExternalFilesDir(MainActivity.this, Environment.DIRECTORY_DOWNLOADS, name);
                }

                ((DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE)).enqueue(request);
                toast(getString(R.string.downloading, name));
            }
        });
    }

    private void askServer() {
        final EditText input = new EditText(this);
        input.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        input.setHint(R.string.server_hint);
        input.setSingleLine(true);
        input.setText(server());

        new AlertDialog.Builder(this)
                .setTitle(R.string.server_title)
                .setView(input)
                .setCancelable(server() != null)
                .setNegativeButton(server() == null ? null : getString(R.string.cancel), null)
                .setNeutralButton(R.string.find_server, new DialogInterface.OnClickListener() {
                    @Override
                    public void onClick(DialogInterface dialog, int which) {
                        connect(true);
                    }
                })
                .setPositiveButton(R.string.save, new DialogInterface.OnClickListener() {
                    @Override
                    public void onClick(DialogInterface dialog, int which) {
                        String address = normalized(input.getText().toString());

                        if (address == null) {
                            toast(getString(R.string.server_invalid));
                            askServer();

                            return;
                        }

                        preferences().edit().putString(SERVER, address).apply();
                        web.clearHistory();
                        open(address);
                    }
                })
                .show();
    }

    private void open(String url) {
        failed = false;
        errorPanel.setVisibility(View.GONE);
        web.loadUrl(url);
    }

    private static String normalized(String typed) {
        String address = typed.trim();

        if (address.isEmpty() || address.contains(" ")) {
            return null;
        }

        if (!address.contains("://")) {
            address = "http://" + address;
        }

        Uri uri = Uri.parse(address);

        if (uri.getHost() == null || uri.getHost().isEmpty()) {
            return null;
        }

        while (address.endsWith("/")) {
            address = address.substring(0, address.length() - 1);
        }

        return address;
    }

    private boolean ownPage(String url) {
        if (server() == null || url == null) {
            return false;
        }

        Uri own = Uri.parse(server());
        Uri other = Uri.parse(url);

        return own.getAuthority() != null && own.getAuthority().equalsIgnoreCase(other.getAuthority());
    }

    private SharedPreferences preferences() {
        return getSharedPreferences(PREFERENCES, MODE_PRIVATE);
    }

    private String server() {
        return preferences().getString(SERVER, null);
    }

    private Button button(int label, View.OnClickListener listener) {
        Button button = new Button(this);
        button.setText(label);
        button.setAllCaps(false);
        button.setOnClickListener(listener);

        return button;
    }

    private static FrameLayout.LayoutParams match() {
        return new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT);
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }

    private void toast(String text) {
        Toast.makeText(this, text, Toast.LENGTH_LONG).show();
    }

    /** То, что странице доступно из приложения: сохранить картинку графика и сменить адрес сервера. */
    private final class Saver {
        @JavascriptInterface
        public void changeServer() {
            runOnUiThread(new Runnable() {
                @Override
                public void run() {
                    if (ownPage(web.getUrl())) {
                        askServer();
                    }
                }
            });
        }

        @JavascriptInterface
        public void save(final String name, final String type, final String base64) {
            runOnUiThread(new Runnable() {
                @Override
                public void run() {
                    if (ownPage(web.getUrl())) {
                        write(name.replaceAll("[\\\\/:*?\"<>|]+", "_"), type, base64);
                    }
                }
            });
        }

        private void write(String name, String type, String base64) {
            try {
                byte[] bytes = Base64.decode(base64, Base64.DEFAULT);

                if (Build.VERSION.SDK_INT >= 29) {
                    ContentValues values = new ContentValues();
                    values.put(MediaStore.Downloads.DISPLAY_NAME, name);
                    values.put(MediaStore.Downloads.MIME_TYPE, type);
                    Uri target = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);

                    try (OutputStream out = getContentResolver().openOutputStream(target)) {
                        out.write(bytes);
                    }
                } else {
                    File target = new File(getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS), name);

                    try (OutputStream out = new FileOutputStream(target)) {
                        out.write(bytes);
                    }
                }

                toast(getString(R.string.saved, name));
            } catch (Exception e) {
                toast(getString(R.string.save_failed));
            }
        }
    }
}
