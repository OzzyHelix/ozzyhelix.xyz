# Arch Linux Installation Guide (with Full Disk Encryption)

## PART 1: Preparation and Disk Partitioning

### 1. Preparation

#### Hardware & Software Requirements

* **USB Flash Drive (4GB or larger):** Used as the installation medium to boot into the Arch Linux live environment.

* **Arch Linux ISO Image:** Download the latest release from the [Arch Linux Download Page](https://www.archlinux.org/download/).

#### Creating a Bootable USB Drive

Writing the ISO directly to the USB stick makes it bootable so your computer can load the installation environment instead of your existing OS.

* **On Windows:** Download and run **Rufus**, select your USB drive and the Arch ISO, and write the image using default settings (GPT/UEFI).

* **On Linux:** Identify your USB device name (e.g., `/dev/sdb`) using `lsblk`, then write the image directly to the block device:

```
sudo dd bs=4M if=/path/to/archlinux.iso of=/dev/sdX status=progress && sync
```

  * **Why `bs=4M` and `sync`?** Reading/writing in 4MB chunks speeds up transfer rates, while `sync` ensures all cached data in memory is physically written to the drive before you unplug it. *(Note: Replace `sdX` with the drive letter, not a partition number like `sdX1`.)*

#### Enabling UEFI Mode and Booting the USB

Modern bootloaders like `systemd-boot` require **UEFI (Unified Extensible Firmware Interface)** rather than legacy BIOS/CSM mode.

1. Check your motherboard manual to ensure **UEFI mode** is enabled and **Secure Boot** is disabled in your firmware settings.

2. Insert the USB stick, reboot, and open your boot menu using your motherboard's hotkey (commonly `F11`, `F12`, `F8`, or `DEL`), or set the USB stick as the primary boot device.

3. Select **“Arch Linux archiso x86_64 UEFI USB”**. Once loaded, you will be dropped into a root shell prompt:

```
root@archiso ~ #
```

#### Verifying Environment Prerequisites

Before partitioning or downloading packages, confirm that networking and UEFI variables are accessible:

* **Test Internet Connectivity:** Arch installs packages directly from online repositories rather than from the USB drive.

```
ping -c 4 www.google.com
```

  *(If using Wi-Fi, connect first using `iwctl`.)*

* **Verify UEFI Boot Mode:** Confirms the kernel booted in UEFI mode and can communicate with motherboard NVRAM.

```
efivar -l
```

  *(If this outputs a list of EFI variables without errors, you are properly booted in UEFI mode.)*

### 2. Disk Partitioning

#### Identifying Target Drives

List all connected storage devices and their capacities so you do not accidentally wipe the wrong drive:

```
lsblk
```

*Example output:*

```
sda 238.5GB – SSD
sdb 931.5GB – HDD
sdc – USB stick
```

#### Wiping the Existing Partition Table

> ⚠️ **Warning:** This permanently destroys all partition data on the target drive.

Clearing old partition metadata prevents conflicts between legacy MBR tables and modern GPT (GUID Partition Table) layouts required by UEFI:

```
gdisk /dev/sdX
```

Inside `gdisk`, enter the following commands sequentially:

* `x`: Enter expert mode.

* `z`: Zap (destroy) the GPT and MBR data structures.

* `y`: Confirm wiping GPT.

* `y`: Confirm blanking MBR.

#### Creating Partitions with `cgdisk`

Launch the terminal UI partition manager:

```
cgdisk /dev/sdX
```

1. **EFI System Partition (ESP):** Stores the bootloader (`systemd-boot`), Linux kernel images (`vmlinuz`), and initial RAM disks (`initramfs`). Because these files cannot be read by the firmware if encrypted, this partition must remain unencrypted.

    * **Size:** `2048MiB` (2 GiB provides ample room for multiple kernels and microcode updates)

    * **Hex Code:** `EF00` (EFI System)

    * **Name:** `boot`

2. **Root (`/`) and Home (`/home`) Partitions:**

    * **Root (`/`):** Holds the core operating system, system libraries, and installed applications (similar to `C:\` on Windows).

    * **Home (`/home`):** Stores personal files, configurations, and user data. Keeping `/home` separate allows you to reinstall or switch Linux distributions later without wiping your personal files.

    * *Option A (Single Partition):* Allocate all remaining free space to one partition (`Hex Code: 8300`, `Name: root`).

    * *Option B (Separate Partitions):* Create a `120GiB` partition named `root` (`8300`), and allocate the remaining space to a partition named `home` (`8300`).

#### Writing the Partition Table

Select **\[Write\] → type `yes` → \[Quit\]**, then run `partprobe /dev/sdX` (or reboot) so the Linux kernel recognizes the new partition layout.

### 3. Formatting & Full Disk Encryption (LUKS2)

We use **LUKS2 (Linux Unified Key Setup)** to encrypt the OS partitions at the block level. While post-quantum algorithms (such as ML-KEM/Dilithium) are not yet standard in block-layer disk encryption, AES-256-XTS (512-bit key) paired with Argon2id provides strong resistance against brute-force and GPU-cracking attacks.

1. **Format the Unencrypted EFI Boot Partition:** UEFI firmware natively reads FAT32 filesystems.

```
mkfs.fat -F32 /dev/sda1
```

2. **Encrypt the Root Partition:** Replace `/dev/sda2` with your target root partition.

```
sudo cryptsetup luksFormat \
 --type luks2 \
 --cipher aes-xts-plain64 \
 --key-size 512 \
 --hash sha256 \
 --pbkdf argon2id \
 --pbkdf-memory 1048576 \
 --pbkdf-parallel 4 \
 --pbkdf-force-iterations 4 \
 /dev/sda2
```

* **Why these flags?** `--cipher aes-xts-plain64 --key-size 512` uses two 256-bit AES keys for disk encryption, while `--pbkdf argon2id` uses 1 GiB of RAM (`1048576` KiB) across 4 threads to make passphrase guessing computationally expensive.

3. **Unlock (Open) the Encrypted Container:** Maps the decrypted block device to `/dev/mapper/cryptroot`.

```
sudo cryptsetup open /dev/sda2 cryptroot
```

4. **Format the Unlocked Volume:** Creates a filesystem inside the decrypted container (you may substitute `btrfs` or `xfs` for `ext4`).

```
mkfs.ext4 /dev/mapper/cryptroot
```

*(Optional)* Repeat steps 2–4 for any additional drives or a separate `/home` partition (e.g., mapping it to `/dev/mapper/crypthome`).

## PART 2: Installing Arch and Configuring the Boot Process

### 1. Mounting Partitions

Mount the filesystems under `/mnt` in the exact hierarchy they will appear in the final system so `pacstrap` installs files to the correct partitions:

```
# 1. Mount the decrypted root filesystem first
mount /dev/mapper/cryptroot /mnt

# 2. Create mount points for boot and home inside /mnt
mkdir -p /mnt/boot /mnt/home

# 3. Mount the unencrypted EFI boot partition
mount /dev/sda1 /mnt/boot

# 4. (Optional) Mount your separate encrypted home partition
mount /dev/mapper/crypthome /mnt/home
```

### 2. Optimizing the Pacman Mirrorlist

Ranking mirrors by download speed prevents slow transfers and timeouts during base installation:

```
cp /etc/pacman.d/mirrorlist /etc/pacman.d/mirrorlist.backup
pacman -Sy pacman-contrib
sed -i 's/^#Server/Server/' /etc/pacman.d/mirrorlist.backup
rankmirrors -n 6 /etc/pacman.d/mirrorlist.backup > /etc/pacman.d/mirrorlist
```

* **Why these commands?** `sed` uncomments all server URLs in the backup file, and `rankmirrors -n 6` tests their latency and writes the 6 fastest servers to your active mirrorlist.

### 3. Installing the Base System

Install the core Linux packages into `/mnt`. We use `linux-zen` because it includes built-in PCIe ACS override patches (useful for GPU passthrough/VFIO) and desktop responsiveness tweaks out of the box:

```
pacstrap -i /mnt base base-devel nano zsh linux-zen linux-zen-headers linux-firmware zram-generator
```

* **Package Breakdown:**

  * `base` & `base-devel`: Core system utilities and build tools (GCC, make, etc.) needed later for compiling AUR packages.

  * `linux-zen` & `linux-zen-headers`: The Zen kernel and its C headers (required for building out-of-tree modules like NVIDIA DKMS drivers).

  * `linux-firmware`: Proprietary blobs required for Wi-Fi cards, GPUs, and motherboard chipsets.

  * `zram-generator`: Creates compressed swap space in RAM without needing an unencrypted swap partition on disk.

### 4. Generating `fstab` and `crypttab`

* **`/etc/fstab`:** Tells Linux which filesystems to automatically mount at boot using persistent **UUIDs** (Universally Unique Identifiers) so drive letter shifts (`sda` vs `sdb`) never break booting.

```
genfstab -U -p /mnt >> /mnt/etc/fstab
nano /mnt/etc/fstab
```

* **`/etc/crypttab`:** Instructs `systemd` to unlock secondary encrypted partitions (such as `crypthome` or secondary data drives) during boot. *(Note: Your root partition is unlocked earlier by the initramfs, not `crypttab`.)*

```
# Replace /dev/sdXY with your secondary encrypted partition (e.g., /dev/sda3)
echo "crypthome UUID=$(blkid -s UUID -o value /dev/sdXY) none luks,discard,no-read-workqueue,no-write-workqueue" >> /mnt/etc/crypttab
cat /mnt/etc/crypttab
```

  * **Why `discard` and `no-*-workqueue`?** `discard` passes TRIM commands through the encryption layer to keep SSDs fast, while `no-read-workqueue` and `no-write-workqueue` bypass kernel crypto worker queues to significantly improve NVMe/SSD I/O throughput.

### 5. Entering the New System (`chroot`)

Change the root directory to `/mnt` so all subsequent commands execute inside your newly installed Arch system rather than the live USB:

```
arch-chroot /mnt
```

### 6. Localization, Time, and Hostname

1. **Language & Locale:** Defines character encoding (`UTF-8`) and system language.

```
nano /etc/locale.gen   # Uncomment en_US.UTF-8 UTF-8
locale-gen
echo "LANG=en_US.UTF-8" > /etc/locale.conf
export LANG=en_US.UTF-8
```

2. **Timezone & Hardware Clock:** Symlinks your local timezone and sets the motherboard RTC (Real-Time Clock) to UTC, preventing time drift across dual-boots or daylight saving changes.

```
ln -sf /usr/share/zoneinfo/America/New_York /etc/localtime
hwclock --systohc --utc
```

3. **Hostname & Periodic SSD TRIM:** Names your machine on the network and enables weekly TRIM maintenance to preserve SSD lifespan and write speeds.

```
echo "yourhostname" > /etc/hostname
systemctl enable fstrim.timer
```

### 7. Enabling the `multilib` Repository

Required to install 32-bit libraries needed by Steam, Wine, and 32-bit NVIDIA Vulkan/OpenGL drivers:

```
nano /etc/pacman.conf
```

Uncomment both lines under `[multilib]`:

```
[multilib]
Include = /etc/pacman.d/mirrorlist
```

Refresh the package database:

```
pacman -Sy
```

### 8. Configuring `mkinitcpio` for Full Disk Encryption

Because your root filesystem is encrypted, the early boot environment (**initramfs**) must load decryption tools before attempting to mount `/`.

1. Install `cryptsetup` inside the chroot:

```
pacman -S cryptsetup
```

2. Edit `/etc/mkinitcpio.conf` and add the **`encrypt`** hook to the `HOOKS=(...)` line **before** `filesystems` (and after `block`):

```
HOOKS=(base udev autodetect microcode modconf kms keyboard keymap consolefont block encrypt filesystems fsck)
```

*(Ensure `keyboard` appears before `encrypt` so you can type your decryption passphrase at boot!)*

3. Rebuild all initial RAM disk images:

```
mkinitcpio -P
```

### 9. User Accounts and `sudo` Privileges

Running daily tasks as `root` is a security risk. Create a standard user and grant administrative access via the `wheel` group:

```
passwd  # Set the root password
useradd -m -g users -G wheel,video,audio,storage -s /bin/bash yourusername
passwd yourusername
```

Enable `sudo` for members of the `wheel` group using `visudo` (which validates syntax to prevent locking yourself out):

```
EDITOR=nano visudo
# Uncomment:
%wheel ALL=(ALL:ALL) ALL
```

### 10. Installing and Configuring `systemd-boot`

We use `systemd-boot` because it is lightweight, fast, and built directly into `systemd`.

1. Mount EFI variables (if not already mounted) and install the bootloader to `/boot`:

```
mount -t efivarfs efivarfs /sys/firmware/efi/efivars
bootctl install
```

2. Create the Arch boot entry configuration:

```
nano /boot/loader/entries/arch.conf
```

Add the base kernel and initramfs paths:

```
title Arch Linux
linux /vmlinuz-linux-zen
initrd /initramfs-linux-zen.img
```

3. Append the kernel boot options so the initramfs knows which encrypted partition to unlock and map to `/dev/mapper/cryptroot` *(replace `/dev/sda2` with your actual encrypted root partition)*:

```
echo "options cryptdevice=UUID=$(blkid -s UUID -o value /dev/sda2):cryptroot root=/dev/mapper/cryptroot zswap.enabled=0 rw" >> /boot/loader/entries/arch.conf
```

* **Why `zswap.enabled=0`?** Disables `zswap` so it does not conflict with `zram-generator`, which we installed earlier.

### 11. Installing CPU Microcode Updates

Microcode patches fix hardware bugs and security vulnerabilities in your processor at boot time.

* **For Intel CPUs:**

```
pacman -S intel-ucode
```

* **For AMD CPUs:**

```
pacman -S amd-ucode
```

Edit `/boot/loader/entries/arch.conf` so the microcode image loads **before** the main `initramfs`:

```
title Arch Linux
linux /vmlinuz-linux-zen
initrd /intel-ucode.img   # Use /amd-ucode.img for AMD processors
initrd /initramfs-linux-zen.img
options cryptdevice=UUID=...
```

### 12. Enabling Networking

Without a network service enabled, you will lose internet access after rebooting out of the live USB:

```
pacman -S networkmanager
systemctl enable NetworkManager.service
```

### 13. Installing NVIDIA Drivers (RTX 20-Series and Newer)

> **Note:** For GTX 10-series, 900-series, or older GPUs, you must use legacy drivers from the AUR (such as `nvidia-580xx-dkms` or `nvidia-470xx-dkms`); check the [Arch Wiki NVIDIA page](https://wiki.archlinux.org/title/NVIDIA) for details.

1. Install the DKMS driver (which automatically rebuilds kernel modules whenever `linux-zen` updates) along with Vulkan, OpenCL, and 32-bit gaming libraries:

```
pacman -S linux-zen-headers nvidia-dkms hip-runtime-nvidia lib32-nvidia-utils lib32-opencl-nvidia libva-nvidia-driver nvidia-settings nvidia-utils opencl-nvidia
```

2. Load NVIDIA modules early in the boot process so Wayland/X11 compositors initialize cleanly without black screens:

```
nano /etc/mkinitcpio.conf
```

Update the `MODULES` line:

```
MODULES=(nvidia nvidia_modeset nvidia_uvm nvidia_drm)
```

Regenerate the initramfs:

```
mkinitcpio -P
```

3. Enable DRM kernel mode setting in `/boot/loader/entries/arch.conf` by appending `nvidia-drm.modeset=1` to your `options` line:

```
options cryptdevice=UUID=<ROOT-UUID>:cryptroot root=/dev/mapper/cryptroot zswap.enabled=0 nvidia-drm.modeset=1 rw
```

*(Tip: If you encrypted multiple drives using the exact same passphrase, `systemd-cryptsetup` automatically caches the passphrase during boot so you only have to type it once.)*

### 14. Exiting and Rebooting

Leave the chroot environment, cleanly unmount all filesystems to prevent data corruption, and reboot into your installed system:

```
exit
umount -R /mnt
reboot
```

*(Remove the USB flash drive once the screen turns off.)*

## PART 3: Post-Installation & Desktop Setup

Log in as your newly created user account (`yourusername`), then configure your graphical desktop environment.

### 1. Input & 3D Graphics Support

Install Synaptics touchpad drivers (for laptops) and Mesa (provides OpenGL/Vulkan utilities and fallback software rendering):

```
sudo pacman -S xf86-input-synaptics mesa
```

### 2. Installing KDE Plasma, SDDM, and Core Apps

Install the KDE Plasma desktop environment, the SDDM login display manager, terminal (`konsole`), build dependencies (`git`, `go`, `wget`), and a web browser:

```
sudo pacman -S plasma sddm konsole git go wget firefox-developer-edition
sudo systemctl enable sddm.service
```

### 3. Fixing NVIDIA Screen Tearing (X11 Sessions)

> **Note:** KDE Plasma uses Wayland by default and is deprecating X11 support, so this X11-specific step may not be needed in the future.

If you use KDE Plasma on X11 and experience horizontal screen tearing:

```
sudo nvidia-settings
```

Navigate to **X Server Display Configuration → Advanced**, enable **Force Composition Pipeline** and **Force Full Composition Pipeline**, and click **Save to X Configuration File**. *(Wayland sessions handle tearing prevention natively.)*

### 4. Installing an AUR Helper (`yay`)

The **Arch User Repository (AUR)** hosts community-maintained build scripts (`PKGBUILDs`) for software not in the official repositories. `yay` automates downloading, compiling, and updating AUR packages:

```
wget https://aur.archlinux.org/cgit/aur.git/snapshot/yay.tar.gz
tar -xvzf yay.tar.gz
cd yay
makepkg -csi
cd ..
rm -rf yay yay.tar.gz
```

* **Why `makepkg -csi`?** `-s` installs missing build dependencies, `-i` installs the resulting package via `pacman`, and `-c` cleans up temporary build files.

### 5. Configuring Chaotic-AUR (Optional Pre-Built AUR Packages)

Compiling large AUR packages (like browsers or custom kernels) from source takes significant time. **Chaotic-AUR** provides pre-compiled binary packages signed by trusted maintainers.

1. Import and locally sign the Chaotic-AUR GPG key, then install its keyring and mirrorlist:

```
sudo pacman-key --recv-key 3056513887B78AEB --keyserver keyserver.ubuntu.com
sudo pacman-key --lsign-key 3056513887B78AEB
sudo pacman -U 'https://cdn-mirror.chaotic.cx/chaotic-aur/chaotic-keyring.pkg.tar.zst'
sudo pacman -U 'https://cdn-mirror.chaotic.cx/chaotic-aur/chaotic-mirrorlist.pkg.tar.zst'
```

*(If keys fail to import, check [aur.chaotic.cx/docs](https://aur.chaotic.cx/docs) for updated key IDs.)*

2. Add the repository to the bottom of `/etc/pacman.conf`:

```
[chaotic-aur]
Include = /etc/pacman.d/chaotic-mirrorlist
```

*(Optional)* You can now install a graphical package manager such as `octopi` via `sudo pacman -S octopi`.

### 6. Hardware Video Acceleration (VA-API)

Offloading video decoding (YouTube, Plex, VLC) from your CPU to your GPU reduces power consumption and heat. Because codec support varies by GPU generation, follow the [Arch Wiki Hardware Video Acceleration Guide](https://wiki.archlinux.org/title/Hardware_video_acceleration) for your specific card.

### 7. Speeding Up Local Compilation (`ccache` & `MAKEFLAGS`)

When building AUR packages locally, `ccache` caches previous C/C++ compilations so rebuilds finish in seconds, while `MAKEFLAGS` enables multi-core compilation.

1. Install `ccache` and configure `/etc/makepkg.conf`:

```
sudo pacman -S ccache
sudo nano /etc/makepkg.conf
```

Update the build environment and thread flags *(adjust `-j` to your CPU thread count + 1, and `-l` to your CPU thread count; e.g., for a 16-thread CPU)*:

```
BUILDENV=(!distcc color ccache check !sign)
MAKEFLAGS="-j17 -l16"
```

2. Export the same settings in `~/.bashrc` for manual builds outside `makepkg`:

```
echo 'export PATH="/usr/lib/ccache/bin/:$PATH"' >> ~/.bashrc
echo 'export MAKEFLAGS="-j17 -l16"' >> ~/.bashrc
source ~/.bashrc
```

## Done!

Your encrypted Arch Linux installation is complete. Reboot (`sudo reboot`) to launch into the SDDM login screen and KDE Plasma.

### References

* [Arch Wiki](https://wiki.archlinux.org)

* [GloriousEggroll's Arch Linux EFI Install Guide](https://www.gloriouseggroll.tv/arch-linux-efi-install-guide/)

* [Tom’s Hardware UEFI Arch Install Guide](http://www.tomshardware.com/faq/id-1860905/install-arch-linux-uefi.html)

* [LinuxVeda Arch Linux Tutorial](http://www.linuxveda.com/2014/06/07/arch-linux-tutorial/)

* [ServerFault: Swap Space on High-Memory Systems](http://serverfault.com/questions/5841/how-much-swap-space-on-a-high-memory-system)
