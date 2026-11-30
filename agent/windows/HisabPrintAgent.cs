// HisabOKitab print agent for Windows (Food group P2). See README.md.
//
// It runs on the shop's own computer, calls OUT to the HisabOKitab server every
// few seconds with its token, takes the print jobs waiting for its shop and
// sends each one's ESC/POS bytes to the printer: a network printer by IP and
// port (raw TCP, usually 9100) or one installed in Windows (USB) by name,
// through the Windows spooler as RAW data. Nothing calls the agent, so no port
// is opened on the shop's network.
//
// C# 5 for .NET Framework 4.x (built into Windows 10 and 11), so it compiles
// with the csc.exe that ships with Windows: see build.ps1.

using System;
using System.Collections;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.ServiceProcess;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;

[assembly: System.Reflection.AssemblyTitle("HisabOKitab Print Agent")]
[assembly: System.Reflection.AssemblyProduct("HisabOKitab")]
[assembly: System.Reflection.AssemblyVersion("1.0.0.0")]

namespace HisabOKitab.PrintAgent
{
    public static class Program
    {
        public const string Version = "1.0.0";
        public const string ServiceName = "HisabPrintAgent";

        public static int Main(string[] args)
        {
            string command = args.Length > 0 ? args[0].ToLowerInvariant() : "";

            try
            {
                switch (command)
                {
                    case "setup":
                        if (args.Length < 3) { Console.WriteLine("Usage: HisabPrintAgent setup <server-url> <token>"); return 2; }
                        Config.Save(args[1], args[2]);
                        Console.WriteLine("Saved. Run \"HisabPrintAgent install\" as administrator to start it with Windows.");
                        return 0;
                    case "install":
                        return Installer.Install();
                    case "uninstall":
                        return Installer.Uninstall();
                    case "console":
                        Console.WriteLine("HisabOKitab print agent " + Version + ". Ctrl+C to stop.");
                        new Agent(Console.WriteLine).Run(new ManualResetEvent(false));
                        return 0;
                    case "":
                        if (!Environment.UserInteractive)
                        {
                            ServiceBase.Run(new AgentService());
                            return 0;
                        }
                        Console.WriteLine("HisabOKitab print agent " + Version);
                        Console.WriteLine("  setup <server-url> <token>   save the server and the token from Printers");
                        Console.WriteLine("  install                      run with Windows (as administrator)");
                        Console.WriteLine("  uninstall                    stop and remove it");
                        Console.WriteLine("  console                      run here, showing what it prints");
                        return 0;
                    default:
                        Console.WriteLine("Unknown command: " + command);
                        return 2;
                }
            }
            catch (Exception e)
            {
                Console.WriteLine("Error: " + e.Message);
                return 1;
            }
        }
    }

    public class AgentService : ServiceBase
    {
        private readonly ManualResetEvent stop = new ManualResetEvent(false);
        private Thread worker;

        public AgentService()
        {
            ServiceName = Program.ServiceName;
        }

        protected override void OnStart(string[] args)
        {
            stop.Reset();
            worker = new Thread(delegate () { new Agent(Log.Write).Run(stop); });
            worker.IsBackground = true;
            worker.Start();
        }

        protected override void OnStop()
        {
            stop.Set();
            if (worker != null) worker.Join(10000);
        }
    }

    public class Agent
    {
        private readonly Action<string> say;
        private readonly JavaScriptSerializer json = new JavaScriptSerializer();

        public Agent(Action<string> say)
        {
            this.say = say;
            ServicePointManager.SecurityProtocol = (SecurityProtocolType)3072; // TLS 1.2
        }

        public void Run(WaitHandle stop)
        {
            string[] config = Config.Load();
            string server = config[0].TrimEnd('/');
            string token = config[1];
            int wait = 3000;

            while (!stop.WaitOne(wait))
            {
                try
                {
                    string body = Post(server + "/print-agent/v1/claim", token, "{\"version\":\"" + Program.Version + "\"}");
                    Dictionary<string, object> reply = json.Deserialize<Dictionary<string, object>>(body);
                    ArrayList jobs = reply.ContainsKey("jobs") ? reply["jobs"] as ArrayList : null;
                    wait = 3000;

                    if (jobs == null) continue;

                    foreach (object item in jobs)
                    {
                        Dictionary<string, object> job = (Dictionary<string, object>)item;
                        string id = Convert.ToString(job["id"]);
                        string error = null;

                        try
                        {
                            Print(Convert.ToString(job["connection"]), Convert.ToString(job["address"]), Convert.FromBase64String(Convert.ToString(job["data"])));
                            say("Printed job " + id + " on " + job["address"]);
                        }
                        catch (Exception e)
                        {
                            error = e.Message;
                            say("Job " + id + " failed: " + error);
                        }

                        string result = error == null ? "{\"printed\":true}" : "{\"printed\":false,\"error\":" + json.Serialize(error) + "}";
                        Post(server + "/print-agent/v1/jobs/" + id + "/result", token, result);
                    }
                }
                catch (WebException e)
                {
                    HttpWebResponse response = e.Response as HttpWebResponse;
                    if (response != null && response.StatusCode == HttpStatusCode.Unauthorized)
                    {
                        say("The token was refused. Make a new one on Printers and run setup again.");
                        wait = 60000;
                    }
                    else
                    {
                        say("Can't reach the server: " + e.Message);
                        wait = 15000;
                    }
                }
                catch (Exception e)
                {
                    say("Error: " + e.Message);
                    wait = 15000;
                }
            }
        }

        public static void Print(string connection, string address, byte[] data)
        {
            if (connection == "network")
            {
                string host = address;
                int port = 9100;
                int colon = address.LastIndexOf(':');
                if (colon > 0) { host = address.Substring(0, colon); port = int.Parse(address.Substring(colon + 1)); }

                using (TcpClient client = new TcpClient())
                {
                    IAsyncResult connecting = client.BeginConnect(host, port, null, null);
                    if (!connecting.AsyncWaitHandle.WaitOne(5000)) throw new IOException("The printer at " + address + " didn't answer.");
                    client.EndConnect(connecting);
                    client.SendTimeout = 10000;
                    using (NetworkStream stream = client.GetStream()) { stream.Write(data, 0, data.Length); stream.Flush(); }
                }
                return;
            }

            if (connection == "windows")
            {
                RawPrinter.Send(address, data);
                return;
            }

            throw new InvalidOperationException("Unknown printer connection: " + connection);
        }

        private static string Post(string url, string token, string body)
        {
            HttpWebRequest request = (HttpWebRequest)WebRequest.Create(url);
            request.Method = "POST";
            request.ContentType = "application/json";
            request.Accept = "application/json";
            request.UserAgent = "HisabPrintAgent/" + Program.Version;
            request.Headers["Authorization"] = "Bearer " + token;
            request.Timeout = 20000;
            byte[] bytes = Encoding.UTF8.GetBytes(body);
            request.ContentLength = bytes.Length;
            using (Stream stream = request.GetRequestStream()) stream.Write(bytes, 0, bytes.Length);
            using (WebResponse response = request.GetResponse())
            using (StreamReader reader = new StreamReader(response.GetResponseStream(), Encoding.UTF8))
                return reader.ReadToEnd();
        }
    }

    // Raw bytes to a printer installed in Windows, through the spooler (the documented
    // OpenPrinter / StartDocPrinter / WritePrinter sequence with the RAW datatype).
    public static class RawPrinter
    {
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private class DocInfo
        {
            [MarshalAs(UnmanagedType.LPWStr)] public string DocName;
            [MarshalAs(UnmanagedType.LPWStr)] public string OutputFile;
            [MarshalAs(UnmanagedType.LPWStr)] public string DataType;
        }

        [DllImport("winspool.drv", EntryPoint = "OpenPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool OpenPrinter(string name, out IntPtr handle, IntPtr defaults);

        [DllImport("winspool.drv", SetLastError = true)]
        private static extern bool ClosePrinter(IntPtr handle);

        [DllImport("winspool.drv", EntryPoint = "StartDocPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool StartDocPrinter(IntPtr handle, int level, [In] DocInfo info);

        [DllImport("winspool.drv", SetLastError = true)]
        private static extern bool EndDocPrinter(IntPtr handle);

        [DllImport("winspool.drv", SetLastError = true)]
        private static extern bool StartPagePrinter(IntPtr handle);

        [DllImport("winspool.drv", SetLastError = true)]
        private static extern bool EndPagePrinter(IntPtr handle);

        [DllImport("winspool.drv", SetLastError = true)]
        private static extern bool WritePrinter(IntPtr handle, IntPtr bytes, int count, out int written);

        public static void Send(string printerName, byte[] data)
        {
            IntPtr handle;
            if (!OpenPrinter(printerName, out handle, IntPtr.Zero)) throw new IOException("Windows has no printer called \"" + printerName + "\".");

            IntPtr buffer = Marshal.AllocCoTaskMem(data.Length);
            try
            {
                Marshal.Copy(data, 0, buffer, data.Length);
                DocInfo info = new DocInfo { DocName = "HisabOKitab ticket", DataType = "RAW" };
                int written;
                if (!StartDocPrinter(handle, 1, info)) throw new IOException("The printer wouldn't start the job.");
                StartPagePrinter(handle);
                bool ok = WritePrinter(handle, buffer, data.Length, out written);
                EndPagePrinter(handle);
                EndDocPrinter(handle);
                if (!ok || written != data.Length) throw new IOException("The printer took only part of the job.");
            }
            finally
            {
                Marshal.FreeCoTaskMem(buffer);
                ClosePrinter(handle);
            }
        }
    }

    public static class Config
    {
        public static string Folder
        {
            get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "HisabPrintAgent"); }
        }

        public static void Save(string server, string token)
        {
            if (!server.StartsWith("https://") && !server.StartsWith("http://localhost")) throw new ArgumentException("The server address must start with https://");
            if (!token.StartsWith("hpa_")) throw new ArgumentException("That isn't a print agent token (it starts with hpa_).");
            Directory.CreateDirectory(Folder);
            File.WriteAllText(Path.Combine(Folder, "agent.ini"), "server=" + server.Trim() + "\r\ntoken=" + token.Trim() + "\r\n");
        }

        public static string[] Load()
        {
            string path = Path.Combine(Folder, "agent.ini");
            if (!File.Exists(path)) throw new FileNotFoundException("Not set up yet: run \"HisabPrintAgent setup <server-url> <token>\".");
            string server = null, token = null;
            foreach (string line in File.ReadAllLines(path))
            {
                if (line.StartsWith("server=")) server = line.Substring(7).Trim();
                if (line.StartsWith("token=")) token = line.Substring(6).Trim();
            }
            if (string.IsNullOrEmpty(server) || string.IsNullOrEmpty(token)) throw new InvalidDataException("agent.ini is missing the server or the token.");
            return new[] { server, token };
        }
    }

    public static class Log
    {
        private static readonly object Gate = new object();

        public static void Write(string message)
        {
            lock (Gate)
            {
                try
                {
                    Directory.CreateDirectory(Config.Folder);
                    string path = Path.Combine(Config.Folder, "agent.log");
                    if (File.Exists(path) && new FileInfo(path).Length > 1024 * 1024) File.Delete(path);
                    File.AppendAllText(path, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + message + "\r\n");
                }
                catch (IOException) { }
            }
        }
    }

    public static class Installer
    {
        public static int Install()
        {
            Config.Load();
            string exe = System.Reflection.Assembly.GetExecutingAssembly().Location;
            int created = Sc("create " + Program.ServiceName + " binPath= \"\\\"" + exe + "\\\"\" start= auto DisplayName= \"HisabOKitab Print Agent\"");
            if (created != 0) return created;
            Sc("description " + Program.ServiceName + " \"Prints kitchen tickets and bills from HisabOKitab.\"");
            Sc("failure " + Program.ServiceName + " reset= 86400 actions= restart/5000/restart/5000/restart/30000");
            return Sc("start " + Program.ServiceName);
        }

        public static int Uninstall()
        {
            Sc("stop " + Program.ServiceName);
            return Sc("delete " + Program.ServiceName);
        }

        private static int Sc(string arguments)
        {
            System.Diagnostics.ProcessStartInfo info = new System.Diagnostics.ProcessStartInfo("sc.exe", arguments);
            info.UseShellExecute = false;
            using (System.Diagnostics.Process process = System.Diagnostics.Process.Start(info))
            {
                process.WaitForExit();
                return process.ExitCode;
            }
        }
    }
}
