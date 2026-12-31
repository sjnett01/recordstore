using System;
using System.Diagnostics;
using System.Drawing;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using System.Windows.Forms;
using System.Xml;

internal static class PreviewMaker
{
    private static readonly string Root = AppDomain.CurrentDomain.BaseDirectory;
    private static readonly CultureInfo Invariant = CultureInfo.InvariantCulture;
    internal const double SectionLength = 29.567;
    private static readonly string[] Effects = {
        "classic-backspin.wav", "transformer-stutter.wav",
        "montage-whoosh-scratch.wav", "vinyl-brake.wav"
    };

    [STAThread]
    private static int Main(string[] args)
    {
        if (args.Length != 0)
        {
            try
            {
                if (args.Length != 8 || args[0] != "--make")
                    throw new ArgumentException("Use --make INPUT OUTPUT START1 START2 START3 TITLE ARTIST");
                Make(args[1], args[2], args.Skip(3).Take(3).Select(ParseStart).ToArray(), args[6], args[7], Console.WriteLine);
                return 0;
            }
            catch (Exception ex) { Console.Error.WriteLine(ex.Message); return 1; }
        }
        Application.EnableVisualStyles();
        Application.SetCompatibleTextRenderingDefault(false);
        Application.Run(new PreviewWindow());
        return 0;
    }

    internal static double ParseStart(string text)
    {
        string[] parts = text.Trim().Split(':');
        double result = 0;
        foreach (var part in parts)
        {
            double value;
            if (!Regex.IsMatch(part, @"^\d+(\.\d+)?$") ||
                !double.TryParse(part, NumberStyles.AllowDecimalPoint, Invariant, out value) ||
                Double.IsInfinity(value))
                throw new ArgumentException("Use seconds or a time such as 1:30 for each section.");
            result = result * 60 + value;
        }
        if (parts.Length > 3 || Double.IsInfinity(result))
            throw new ArgumentException("Use seconds or a time such as 1:30 for each section.");
        return Math.Round(result, 3);
    }

    private static string Quote(string value)
    {
        return "\"" + Regex.Replace(value, "(\\\\*)(\"|$)", "$1$1$2")
            .Replace("\"", "\\\"") + "\"";
    }

    private static string Run(string program, params string[] args)
    {
        string path = Path.Combine(Root, "bin", program + ".exe");
        if (!File.Exists(path))
            throw new FileNotFoundException(program + " is missing. Extract the entire ZIP before opening Preview Maker.");
        using (var process = Process.Start(new ProcessStartInfo {
            FileName = path,
            Arguments = String.Join(" ", args.Select(Quote)),
            UseShellExecute = false, CreateNoWindow = true,
            RedirectStandardOutput = true, RedirectStandardError = true,
            StandardOutputEncoding = Encoding.UTF8, StandardErrorEncoding = Encoding.UTF8
        }))
        {
            var stdout = process.StandardOutput.ReadToEndAsync();
            var stderr = process.StandardError.ReadToEndAsync();
            if (!process.WaitForExit(180000))
            {
                process.Kill();
                process.WaitForExit();
                throw new IOException(program + " took too long and was stopped.");
            }
            Task.WaitAll(stdout, stderr);
            if (process.ExitCode != 0)
                throw new IOException(program + " could not process the audio.\n" + stderr.Result.Trim());
            return stdout.Result.Trim();
        }
    }

    internal sealed class MasterInfo
    {
        internal double Duration;
        internal string Title;
        internal string Artist;
    }

    private static string ReadTag(XmlNode parent, string name)
    {
        if (parent == null) return "";
        foreach (XmlElement tag in parent.SelectNodes("tags/tag"))
            if (String.Equals(tag.GetAttribute("key"), name, StringComparison.OrdinalIgnoreCase))
                return tag.GetAttribute("value").Trim();
        return "";
    }

    internal static MasterInfo Probe(string source)
    {
        if (!File.Exists(source)) throw new FileNotFoundException("Choose an existing WAV or MP3 master.");
        string info = Run("ffprobe", "-v", "error", "-protocol_whitelist", "file", "-format_whitelist", "wav,mp3",
            "-select_streams", "a:0", "-show_entries", "stream=duration:stream_tags=title,artist:format_tags=title,artist",
            "-of", "xml", Path.GetFullPath(source));
        var xml = new XmlDocument { XmlResolver = null };
        xml.LoadXml(info);
        var stream = xml.SelectSingleNode("/ffprobe/streams/stream") as XmlElement;
        var format = xml.SelectSingleNode("/ffprobe/format");
        double seconds;
        if (stream == null || !Double.TryParse(stream.GetAttribute("duration"), NumberStyles.Float, Invariant, out seconds) ||
            Double.IsInfinity(seconds) || Double.IsNaN(seconds) || seconds < SectionLength)
            throw new ArgumentException("Choose a WAV or MP3 master with at least 29.567 seconds of audio.");
        string title = ReadTag(format, "title");
        string artist = ReadTag(format, "artist");
        return new MasterInfo { Duration = seconds,
            Title = title.Length > 0 ? title : ReadTag(stream, "title"),
            Artist = artist.Length > 0 ? artist : ReadTag(stream, "artist") };
    }

    private static void Encode(params string[] args)
    {
        Run("ffmpeg", new[] { "-nostdin", "-hide_banner", "-loglevel", "error", "-y" }.Concat(args).ToArray());
    }

    internal static void ValidateStarts(double[] starts, double duration)
    {
        if (starts.Length != 3 || starts.Any(s => s + SectionLength > duration + 0.001))
            throw new ArgumentException("Each start must leave at least 29.567 seconds of audio before the end of the master.");
    }

    internal static void ValidateMetadata(string title, string artist)
    {
        if (String.IsNullOrWhiteSpace(title) || String.IsNullOrWhiteSpace(artist))
            throw new ArgumentException("Enter the track title and artist credit.");
    }

    internal static void Make(string source, string output, double[] starts, string title, string artist, Action<string> progress)
    {
        ValidateMetadata(title, artist);
        source = Path.GetFullPath(source);
        output = Path.GetFullPath(output);
        if (!String.Equals(Path.GetExtension(output), ".m4a", StringComparison.OrdinalIgnoreCase) ||
            String.Equals(source, output, StringComparison.OrdinalIgnoreCase))
            throw new ArgumentException("Save the preview as a separate .m4a file.");
        ValidateStarts(starts, Probe(source).Duration);
        var random = new Random();
        int first = random.Next(Effects.Length);
        int second = (first + 1 + random.Next(Effects.Length - 1)) % Effects.Length;
        string[] chosen = { Effects[first], Effects[second] };
        string temp = Path.Combine(Path.GetTempPath(), "recordstore-preview-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(temp);
        string staged = Path.Combine(Path.GetDirectoryName(output), ".recordstore-" + Guid.NewGuid().ToString("N") + ".m4a");
        try
        {
            for (int i = 0; i < 3; i++)
            {
                progress("Cutting section " + (i + 1) + " of 3…");
                Encode("-protocol_whitelist", "file", "-format_whitelist", "wav,mp3", "-ss", starts[i].ToString("0.000", Invariant),
                    "-i", source, "-t", "29.567", "-map", "0:a:0", "-c:a", "pcm_s16le",
                    "-ar", "44100", "-ac", "2", Path.Combine(temp, "section" + i + ".wav"));
            }
            progress("Adding " + chosen[0] + " and " + chosen[1] + "…");
            for (int i = 0; i < 2; i++)
            {
                string effect = Path.Combine(Root, "effects", chosen[i]);
                if (!File.Exists(effect))
                    throw new FileNotFoundException("Transition files are missing. Extract the entire ZIP.");
                Encode("-protocol_whitelist", "file", "-f", "wav", "-i", effect, "-t", "0.65", "-map", "0:a:0",
                    "-af", "afade=t=in:st=0:d=0.015,afade=t=out:st=0.55:d=0.10,loudnorm=I=-14:TP=-1.5:LRA=7,apad",
                    "-c:a", "pcm_s16le", "-ar", "44100", "-ac", "2",
                    Path.Combine(temp, "effect" + i + ".wav"));
            }
            string manifest = Path.Combine(temp, "montage.txt");
            File.WriteAllText(manifest,
                "file section0.wav\nfile effect0.wav\nfile section1.wav\nfile effect1.wav\nfile section2.wav\n",
                Encoding.ASCII);
            progress("Encoding the 90-second M4A…");
            Encode("-protocol_whitelist", "file", "-f", "concat", "-safe", "1", "-i", manifest,
                "-map", "0:a:0", "-map_metadata", "-1", "-c:a", "aac", "-b:a", "192k", "-ar", "44100",
                "-ac", "2", "-t", "90", "-af", "afade=t=in:st=0:d=5,afade=t=out:st=85:d=5",
                "-movflags", "+faststart", "-metadata", "title=" + title.Trim(),
                "-metadata", "artist=" + artist.Trim(), staged);
            if (File.Exists(output)) File.Replace(staged, output, null);
            else File.Move(staged, output);
        }
        finally
        {
            try { File.Delete(staged); } catch (IOException) { }
            try { Directory.Delete(temp, true); } catch (IOException) { }
        }
    }
}

internal sealed class PreviewWindow : Form
{
    private readonly TextBox source = new TextBox { ReadOnly = true, Dock = DockStyle.Fill };
    private readonly TextBox title = new TextBox { Dock = DockStyle.Top, AccessibleName = "Track title" };
    private readonly TextBox artist = new TextBox { Dock = DockStyle.Top, AccessibleName = "Artist credit" };
    private readonly TextBox[] starts = { new TextBox(), new TextBox(), new TextBox() };
    private readonly Label status = new Label { AutoSize = true, MaximumSize = new Size(510, 0) };
    private readonly Button browse = new Button { Text = "Choose master…", AutoSize = true, Enabled = true };
    private readonly Button make = new Button { Text = "Save M4A preview…", AutoSize = true, Enabled = false };
    private double duration;
    private bool busy;

    internal PreviewWindow()
    {
        Text = "RecordStore Preview Maker";
        AutoScaleMode = AutoScaleMode.Font;
        Font = SystemFonts.MessageBoxFont;
        ClientSize = new Size(580, 395);
        MinimumSize = new Size(550, 420);
        StartPosition = FormStartPosition.CenterScreen;
        var layout = new TableLayoutPanel { Dock = DockStyle.Fill, Padding = new Padding(18), ColumnCount = 1, AutoScroll = true };
        Controls.Add(layout);
        layout.Controls.Add(new Label { Text = "Make a 90-second preview on this PC", AutoSize = true,
            Font = new Font(Font.FontFamily, 14, FontStyle.Bold) });
        layout.Controls.Add(new Label { Text = "Choose a WAV or MP3 master and three sections.\nTwo different transitions are picked at random each time.", AutoSize = true, Margin = new Padding(3, 6, 3, 13) });
        var fileRow = new TableLayoutPanel { AutoSize = true, ColumnCount = 2, Dock = DockStyle.Top };
        fileRow.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
        fileRow.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));
        source.AccessibleName = "Master file";
        fileRow.Controls.Add(source, 0, 0);
        fileRow.Controls.Add(browse, 1, 0);
        layout.Controls.Add(fileRow);
        var metadataRow = new TableLayoutPanel { AutoSize = true, Dock = DockStyle.Top, ColumnCount = 2 };
        metadataRow.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 50));
        metadataRow.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 50));
        metadataRow.Controls.Add(new Label { Text = "Track title", AutoSize = true }, 0, 0);
        metadataRow.Controls.Add(new Label { Text = "Artist credit (e.g. Artist 1 x Artist 2)", AutoSize = true }, 1, 0);
        metadataRow.Controls.Add(title, 0, 1);
        metadataRow.Controls.Add(artist, 1, 1);
        layout.Controls.Add(metadataRow);
        var timeRow = new FlowLayoutPanel { AutoSize = true, Dock = DockStyle.Top, WrapContents = false, Margin = new Padding(0, 10, 0, 10) };
        for (int i = 0; i < starts.Length; i++)
        {
            string sectionLabel = "Section " + (i + 1) + " start";
            var field = new TableLayoutPanel { AutoSize = true, ColumnCount = 1, Margin = new Padding(3, 0, 16, 0) };
            field.Controls.Add(new Label { Text = sectionLabel, AutoSize = true });
            starts[i].Width = 110;
            starts[i].AccessibleName = sectionLabel;
            field.Controls.Add(starts[i]);
            timeRow.Controls.Add(field);
        }
        layout.Controls.Add(timeRow);
        layout.Controls.Add(make);
        status.Text = "No master selected. Audio is never uploaded by this app.";
        status.Margin = new Padding(3, 9, 3, 0);
        layout.Controls.Add(status);
        browse.Click += async delegate { await ChooseFile(); };
        make.Click += async delegate { await SavePreview(); };
        FormClosing += delegate(object sender, FormClosingEventArgs e) { if (busy) e.Cancel = true; };
    }

    private void SetBusy(bool value)
    {
        busy = value;
        browse.Enabled = !value;
        make.Enabled = !value && duration > 0;
        title.Enabled = artist.Enabled = !value;
        foreach (var start in starts) start.Enabled = !value;
    }

    private async Task ChooseFile()
    {
        using (var dialog = new OpenFileDialog { Filter = "Audio masters (*.wav;*.mp3)|*.wav;*.mp3", Title = "Choose your master" })
        {
            if (dialog.ShowDialog(this) != DialogResult.OK) return;
            SetBusy(true);
            source.Text = dialog.FileName;
            title.Clear();
            artist.Clear();
            duration = 0;
            status.Text = "Checking the master…";
            try
            {
                var master = await Task.Run(() => PreviewMaker.Probe(dialog.FileName));
                duration = master.Duration;
                title.Text = master.Title;
                artist.Text = master.Artist;
                double last = Math.Max(0, duration - PreviewMaker.SectionLength);
                double[] suggested = last >= 150 ? new[] { 30.0, 90.0, 150.0 }
                    : new[] { 0.0, last / 2, last };
                for (int i = 0; i < starts.Length; i++)
                    starts[i].Text = (Math.Floor(suggested[i] * 1000) / 1000).ToString("0.###", CultureInfo.InvariantCulture);
                status.Text = "Master length: " + TimeSpan.FromSeconds(duration).ToString(@"hh\:mm\:ss") +
                    ". Enter seconds or times such as 1:30.";
            }
            catch (Exception ex) { ShowError(ex); }
            finally { SetBusy(false); }
        }
    }

    private async Task SavePreview()
    {
        try
        {
            var values = starts.Select(t => PreviewMaker.ParseStart(t.Text)).ToArray();
            PreviewMaker.ValidateStarts(values, duration);
            string trackTitle = title.Text;
            string artistCredit = artist.Text;
            PreviewMaker.ValidateMetadata(trackTitle, artistCredit);
            string input = source.Text;
            using (var dialog = new SaveFileDialog { Filter = "M4A audio (*.m4a)|*.m4a", DefaultExt = "m4a",
                FileName = Path.GetFileNameWithoutExtension(input) + "-preview.m4a", OverwritePrompt = true })
            {
                if (dialog.ShowDialog(this) != DialogResult.OK) return;
                SetBusy(true);
                var progress = new Progress<string>(step => status.Text = step);
                await Task.Run(() => PreviewMaker.Make(input, dialog.FileName, values, trackTitle, artistCredit, ((IProgress<string>)progress).Report));
                status.Text = "Saved " + Path.GetFileName(dialog.FileName) + ". Upload it in RecordStore’s manual preview field.";
            }
        }
        catch (Exception ex) { ShowError(ex); }
        finally { SetBusy(false); }
    }

    private void ShowError(Exception error)
    {
        status.Text = "Could not process the audio.";
        MessageBox.Show(this, error.Message, Text, MessageBoxButtons.OK, MessageBoxIcon.Warning);
    }
}
