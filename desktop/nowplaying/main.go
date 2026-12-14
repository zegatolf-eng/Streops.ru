// Windows console launcher for the bundled, readable Windows PowerShell script.
package main

import (
	_ "embed"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
)

//go:embed nowplaying.ps1
var script string

func main() {
	cmd := exec.Command(filepath.Join(os.Getenv("SystemRoot"), "System32", "WindowsPowerShell", "v1.0", "powershell.exe"), "-NoLogo", "-NoProfile", "-Command", script)
	cmd.Stdin, cmd.Stdout, cmd.Stderr = os.Stdin, os.Stdout, os.Stderr
	if err := cmd.Run(); err != nil {
		fmt.Println("STREOPS: Windows media sessions unavailable. Press Enter to close.")
		fmt.Scanln()
		os.Exit(1)
	}
}
